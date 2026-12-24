<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rekening bank yang membayar nota ini langsung (dari mutasi), menggantikan Kas Kecil batch-nya. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('realisasi_items', 'bank_account_id')) {
            Schema::table('realisasi_items', fn (Blueprint $table) => $table->unsignedBigInteger('bank_account_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        Schema::table('realisasi_items', fn (Blueprint $table) => $table->dropColumn('bank_account_id'));
    }
};
