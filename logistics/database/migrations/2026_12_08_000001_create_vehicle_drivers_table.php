<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Araca şoför atama: şoförler sık değişir; her atama ayrı satır olarak saklanır (geçmiş).
     * Aracın güncel şoförü released_at = null olan satırdır.
     * users.password_set_at: şoför hesabı ilk girişte telefon doğrulaması + şifre oluşturur (null = henüz oluşturmadı).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_set_at')->nullable()->after('password');
        });

        Schema::create('vehicle_drivers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_user_id')->index();
            $table->unsignedBigInteger('user_car_id')->index();
            $table->unsignedBigInteger('driver_user_id')->index();
            // Atama anında aracın başlamamış işi (varsa)
            $table->unsignedBigInteger('shipment_id')->nullable();
            // Atama anındaki bilgiler (şoför hesabı sonradan değişse de kayıt kalır)
            $table->string('full_name', 120);
            $table->string('phone', 20);
            $table->timestamp('assigned_at');
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->index(['user_car_id', 'released_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_drivers');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_set_at');
        });
    }
};
