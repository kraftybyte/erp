<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jenis rekening: 'bank' (rekening bank/kas biasa) atau 'kas_kecil' (petty cash
 * di tangan satu pemegang). Kolomnya sudah ada di sebagian besar instalasi;
 * dipastikan ada. Data tidak diubah: semua rekening lama tetap 'bank'.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_accounts', 'type')) {
            Schema::table('payment_accounts', function (Blueprint $table) {
                $table->string('type')->default('bank')->after('name');
            });
        }
    }

    public function down(): void
    {
        // Kolomnya sudah ada sebelum migrasi ini di banyak instalasi: tidak dihapus.
    }
};
