<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\ShipmentOrder;
use App\Models\User;
use App\Models\UserCar;
use App\Models\VehicleDriver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Araca şoför atama.
 * - Şoför hesabı (users.type = driver) geçicidir: araç sahibi atar, değiştirir, kaldırır. Her atama vehicle_drivers'ta saklanır.
 * - Aracın başlamamış işi şoföre verilir (shipments_order.driver_user_id); araç sonradan iş alırsa iş de güncel şoföre gider.
 * - Şoföre SMS + (uygulaması varsa) push gider. Şoför ilk girişte telefon doğrulaması ile kendi şifresini oluşturur.
 */
class VehicleDriverService
{
    public function __construct(
        private readonly SMSService $sms,
        private readonly ExpoPushService $push,
    ) {}

    /** 05xx / +90 / boşluklu girişleri 10 haneye indirir; geçersizse null */
    public static function normalizePhone(string $raw): ?string
    {
        $phone = preg_replace('/\D+/', '', $raw);
        if (strlen($phone) === 11 && str_starts_with($phone, '0')) {
            $phone = substr($phone, 1);
        }
        if (strlen($phone) === 12 && str_starts_with($phone, '90')) {
            $phone = substr($phone, 2);
        }

        return strlen($phone) === 10 ? $phone : null;
    }

    public function currentFor(UserCar $car): ?VehicleDriver
    {
        return VehicleDriver::current()->where('user_car_id', $car->id)->latest('assigned_at')->first();
    }

    /**
     * Şoför hesabını oluşturur / günceller. Hata varsa mesaj (string) döner.
     * Telefon başka bir (şoför olmayan) hesaptaysa ya da başka bir araç sahibinde aktif şoförse kullanılamaz.
     */
    public function upsertDriver(User $owner, string $fullName, string $phone): User|string
    {
        $existing = User::where('phone', $phone)->first();
        if ($existing && (string) $existing->type !== 'driver') {
            return 'Bu telefon numarası başka bir hesapta kayıtlı.';
        }
        if ($existing && (int) $existing->parent_user_id !== (int) $owner->id && $this->isBusyElsewhere($existing, $owner)) {
            return 'Bu şoför şu anda başka bir araç sahibinin aracında görevli.';
        }

        $name = trim(preg_replace('/\s+/', ' ', $fullName));
        $parts = explode(' ', $name);
        $last = count($parts) > 1 ? array_pop($parts) : '';
        $first = implode(' ', $parts);

        $driver = $existing ?? new User;
        $attrs = [
            'first_name' => $first,
            'last_name' => $last,
            'phone' => $phone,
            // E-posta zorunlu alan: şoföre ait olmayan yer tutucu (giriş telefonla)
            'email' => $existing?->email ?: 'surucu.'.$phone.'@surucu.tasibul.invalid',
            'type' => 'driver',
            'parent_user_id' => $owner->id,
            'status' => UserStatus::ACTIVE->value,
            'phone_verify' => true,
            'email_verify' => false,
            'payment_confirm' => 1,
        ];
        // Şifresini henüz oluşturmamış şoför: tahmin edilemez geçici şifre (ilk girişte kendisi oluşturur)
        if (! $existing || ! $existing->password_set_at) {
            $attrs['password'] = bin2hex(random_bytes(16));
            $attrs['password_set_at'] = null;
        }
        $driver->forceFill($attrs)->save();

        return $driver;
    }

    /** Başka sahipte güncel ataması ya da bitmemiş işi var mı */
    private function isBusyElsewhere(User $driver, User $owner): bool
    {
        $assigned = VehicleDriver::current()
            ->where('driver_user_id', $driver->id)
            ->where('owner_user_id', '!=', $owner->id)
            ->exists();
        if ($assigned) {
            return true;
        }

        return ShipmentOrder::where('driver_user_id', $driver->id)
            ->where('buyer_user', '!=', $owner->id)
            ->whereHas('shipment', fn ($q) => $q->where('status', 'accepted'))
            ->exists();
    }

    /**
     * Aracın başlamamış onaylı işleri (araç seçilmiş ya da teklif bu araçla verilmiş).
     *
     * @return \Illuminate\Support\Collection<int, ShipmentOrder>
     */
    public function pendingOrdersForCar(User $owner, UserCar $car)
    {
        return ShipmentOrder::with([
            'shipment' => fn ($q) => $q->with([
                'requests' => fn ($r) => $r->where('status', 'accepted')->where('user_id', $owner->id),
            ]),
        ])
            ->where('buyer_user', $owner->id)
            ->whereNull('started_at')
            ->whereHas('shipment', fn ($q) => $q->where('status', 'accepted'))
            ->get()
            ->filter(function (ShipmentOrder $o) use ($car) {
                $carId = $o->user_car_id ?: $o->shipment?->requests->first()?->user_car_id;

                return (int) $carId === (int) $car->id;
            })
            ->sortBy(fn (ShipmentOrder $o) => $o->shipment?->departure_date?->timestamp ?? PHP_INT_MAX)
            ->values();
    }

    /** Araçta başlamış (yoldaki) iş var mı: o sırada şoför değiştirilemez */
    public function hasStartedJob(User $owner, UserCar $car): bool
    {
        return ShipmentOrder::where('buyer_user', $owner->id)
            ->where('user_car_id', $car->id)
            ->whereNotNull('started_at')
            ->whereHas('shipment', fn ($q) => $q->where('status', 'accepted'))
            ->exists();
    }

    /**
     * Araca şoför atar: önceki şoför bırakılır, başlamamış işler yeni şoföre verilir, şoföre bildirim gider.
     *
     * @return array{driver: User, assignment: VehicleDriver, order: ?ShipmentOrder}|string
     */
    public function assign(User $owner, UserCar $car, string $fullName, string $phone): array|string
    {
        if ($this->hasStartedJob($owner, $car)) {
            return 'Araç yoldayken şoför değiştirilemez. İş teslim edildikten sonra tekrar deneyin.';
        }

        $result = DB::transaction(function () use ($owner, $car, $fullName, $phone) {
            $driver = $this->upsertDriver($owner, $fullName, $phone);
            if (is_string($driver)) {
                return $driver;
            }

            $this->releaseCurrent($car, keepJobs: true);

            $orders = $this->pendingOrdersForCar($owner, $car);
            foreach ($orders as $o) {
                $o->update(['driver_user_id' => $driver->id, 'user_car_id' => $car->id]);
            }

            $assignment = VehicleDriver::create([
                'owner_user_id' => $owner->id,
                'user_car_id' => $car->id,
                'driver_user_id' => $driver->id,
                'shipment_id' => $orders->first()?->shipment_id,
                'full_name' => trim($driver->first_name.' '.$driver->last_name),
                'phone' => $driver->phone,
                'assigned_at' => now(),
            ]);

            return ['driver' => $driver, 'assignment' => $assignment, 'order' => $orders->first()];
        });

        if (is_array($result)) {
            $this->notifyAssigned($result['driver'], $car, $result['order']);
        }

        return $result;
    }

    /** Araç sahibinin kendini şoför olarak atadığı araç (en fazla bir tane) */
    public function selfAssignment(User $owner): ?VehicleDriver
    {
        return VehicleDriver::current()
            ->where('owner_user_id', $owner->id)
            ->where('driver_user_id', $owner->id)
            ->with('car')
            ->first();
    }

    /**
     * Araç sahibi kendini araca şoför atar: şoför hesabı / SMS yok; araç sahibi yalnızca bir aracın şoförü olabilir.
     * Aracın başlamamış işleri araç sahibinde kalır (driver_user_id = null).
     *
     * @return array{driver: User, assignment: VehicleDriver, order: ?ShipmentOrder}|string
     */
    public function assignSelf(User $owner, UserCar $car): array|string
    {
        if ($this->hasStartedJob($owner, $car)) {
            return 'Araç yoldayken şoför değiştirilemez. İş teslim edildikten sonra tekrar deneyin.';
        }
        $existing = $this->selfAssignment($owner);
        if ($existing && (int) $existing->user_car_id !== (int) $car->id) {
            $plate = $existing->car?->plate ?: 'başka bir';
            return "Zaten {$plate} plakalı aracın şoförüsünüz. Kendinizi yalnızca bir araca atayabilirsiniz; önce o araçtan kendinizi kaldırın.";
        }
        if ($existing) {
            return 'Bu aracın şoförü zaten sizsiniz.';
        }

        return DB::transaction(function () use ($owner, $car) {
            $this->releaseCurrent($car);
            $assignment = VehicleDriver::create([
                'owner_user_id' => $owner->id,
                'user_car_id' => $car->id,
                'driver_user_id' => $owner->id,
                'shipment_id' => null,
                'full_name' => trim($owner->first_name.' '.$owner->last_name),
                'phone' => (string) $owner->phone,
                'assigned_at' => now(),
            ]);
            $assignment->setRelation('driver', $owner);

            return ['driver' => $owner, 'assignment' => $assignment, 'order' => null];
        });
    }

    /**
     * Aracın güncel şoförünü bırakır. keepJobs=false ise başlamamış işler araç sahibine geri döner.
     * Şoförün başka görevi kalmadıysa açık oturumları kapatılır (hesap kalıcı değildir).
     */
    public function releaseCurrent(UserCar $car, bool $keepJobs = false): ?VehicleDriver
    {
        $current = $this->currentFor($car);
        if (! $current) {
            return null;
        }
        $current->update(['released_at' => now()]);

        ShipmentOrder::where('driver_user_id', $current->driver_user_id)
            ->where('buyer_user', $current->owner_user_id)
            ->where('user_car_id', $car->id)
            ->whereNull('started_at')
            ->whereHas('shipment', fn ($q) => $q->where('status', 'accepted'))
            ->update(['driver_user_id' => null]);

        $driver = $current->driver;
        if ($driver && (string) $driver->type === 'driver' && ! $this->hasAnyDuty($driver)) {
            $driver->tokens()->delete();
        }

        return $current;
    }

    private function hasAnyDuty(User $driver): bool
    {
        return VehicleDriver::current()->where('driver_user_id', $driver->id)->exists()
            || ShipmentOrder::where('driver_user_id', $driver->id)
                ->whereHas('shipment', fn ($q) => $q->where('status', 'accepted'))
                ->exists();
    }

    /**
     * Araç yeni bir iş aldığında (teklif kabulü / araç seçimi) iş aracın güncel şoförüne verilir.
     * Dönen değer: işi alan şoför (yoksa null).
     */
    public function applyToOrder(ShipmentOrder $order): ?User
    {
        if ($order->started_at || ! $order->user_car_id) {
            return null;
        }
        $car = UserCar::find($order->user_car_id);
        if (! $car || (int) $car->user_id !== (int) $order->buyer_user) {
            return null;
        }
        $current = $this->currentFor($car);
        if (! $current || (int) $order->driver_user_id === (int) $current->driver_user_id) {
            return null;
        }
        if ((int) $current->driver_user_id === (int) $order->buyer_user) {
            return null;
        }
        $order->update(['driver_user_id' => $current->driver_user_id]);
        $driver = $current->driver;
        if ($driver) {
            $this->notifyAssigned($driver, $car, $order);
        }

        return $driver;
    }

    /** "XXX -> YYY işine şoför olarak atandınız..." (iş yoksa plaka ile) */
    public function notifyAssigned(User $driver, UserCar $car, ?ShipmentOrder $order): void
    {
        $order?->loadMissing('shipment');
        $s = $order?->shipment;
        $from = $s ? (trim((string) $s->f_where_city) ?: '-') : null;
        $to = $s ? (trim((string) $s->t_where_city) ?: '-') : null;

        $message = $s
            ? "{$from} -> {$to} işine şoför olarak atandınız. TaşıBul uygulamasını indirerek işi görüntüleyip işi başlatabilirsiniz."
            : "{$car->plate} plakalı araca şoför olarak atandınız. TaşıBul uygulamasını indirerek size verilen işleri görüntüleyip başlatabilirsiniz.";

        Log::info('driver.assigned', [
            'driver_id' => $driver->id,
            'phone' => $driver->phone,
            'user_car_id' => $car->id,
            'shipment_id' => $s?->id,
            'message' => $message,
        ]);

        try {
            $this->sms->send1toN((string) $driver->phone, $message);
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            $this->push->sendToUser($driver, 'Şoför ataması', $message, [
                'type' => 'driver_assigned',
                'shipment_id' => $s ? (string) $s->id : '',
            ], ['driver_id' => $driver->id]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Genel Bakış / şoför Hesabım için özet */
    public static function present(?VehicleDriver $a): ?array
    {
        if (! $a) {
            return null;
        }

        return [
            'id' => (int) $a->driver_user_id,
            'assignment_id' => (int) $a->id,
            'name' => $a->full_name,
            'phone' => $a->phone,
            'assigned_at' => $a->assigned_at?->toIso8601String(),
            // Araç sahibi kendini atadıysa true (şoför hesabı yok)
            'self' => (int) $a->driver_user_id === (int) $a->owner_user_id,
            // Şoför uygulamaya girip şifresini oluşturdu mu (araç sahibi için her zaman true)
            'activated' => (int) $a->driver_user_id === (int) $a->owner_user_id || (bool) $a->driver?->password_set_at,
        ];
    }
}
