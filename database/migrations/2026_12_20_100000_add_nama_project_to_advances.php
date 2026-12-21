<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sebutan project di lapangan (opsional), selain project yang dipilih:
 * kadang project dikenal dengan istilah baru, bukan nama PT-nya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('advances', 'nama_project')) {
            Schema::table('advances', fn (Blueprint $table) => $table->string('nama_project', 150)->nullable()->after('project_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('advances', 'nama_project')) {
            Schema::table('advances', fn (Blueprint $table) => $table->dropColumn('nama_project'));
        }
    }
};
