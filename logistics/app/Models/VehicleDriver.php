<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Araca şoför ataması (geçmiş dahil). Güncel şoför: released_at = null. */
class VehicleDriver extends Model
{
    protected $fillable = [
        'owner_user_id',
        'user_car_id',
        'driver_user_id',
        'shipment_id',
        'full_name',
        'phone',
        'assigned_at',
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_user_id');
    }

    public function car(): BelongsTo
    {
        return $this->belongsTo(UserCar::class, 'user_car_id');
    }

    public function scopeCurrent($query)
    {
        return $query->whereNull('released_at');
    }
}
