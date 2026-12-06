<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yük sahibi hesap doğrulaması: e-vergi levhası (PDF / JPG / PNG).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'tax_plate_doc')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->string('tax_plate_doc')->nullable()->after('src_doc');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'tax_plate_doc')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('tax_plate_doc');
        });
    }
};
