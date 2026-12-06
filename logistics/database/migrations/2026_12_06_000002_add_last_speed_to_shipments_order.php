<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aracın anlık hızı (km/s): araç sahibinin Genel Bakış'ındaki hız göstergesi.
 * Mobil konumla birlikte `speed` gönderir; göndermezse iki konum arasından hesaplanır.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('shipments_order', 'last_speed')) {
            return;
        }
        Schema::table('shipments_order', function (Blueprint $table) {
            $table->decimal('last_speed', 5, 1)->nullable()->after('last_lng');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('shipments_order', 'last_speed')) {
            return;
        }
        Schema::table('shipments_order', function (Blueprint $table) {
            $table->dropColumn('last_speed');
        });
    }
};
