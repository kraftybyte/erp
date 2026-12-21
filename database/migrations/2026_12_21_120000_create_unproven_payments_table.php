<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Uang keluar di mutasi rekening yang belum ada pasangannya di ERP (expense,
 * advance, nota, gaji, petty cash): disimpan saat mutasi diunggah, hilang
 * dari daftar saat mutasinya dicatat. Halaman Finance → Pembayaran tanpa bukti.
 *
 * Izin Shield unproven::payment: melihat untuk peran yang boleh melihat Mutasi
 * Rekening, mencocokkan / menandai beres untuk peran yang boleh mengunggah mutasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('unproven_payments')) {
            Schema::create('unproven_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payment_account_id')->constrained('payment_accounts');
                $table->string('fingerprint', 64);
                $table->date('mutation_date');
                $table->decimal('amount', 15, 2);
                $table->text('description');
                $table->text('note')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('resolved_note', 500)->nullable();
                $table->timestamps();

                $table->unique(['payment_account_id', 'fingerprint']);
                $table->index('mutation_date');
            });
        }

        $guard  = config('auth.defaults.guard', 'web');
        $grants = ['view_any_unproven::payment' => 'view_any_bank::mutation', 'update_unproven::payment' => 'create_bank::mutation'];

        foreach ($grants as $name => $existing) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => $guard]);

            Role::where('guard_name', $guard)
                ->where(fn ($query) => $query->where('name', 'super_admin')->orWhereHas('permissions', fn ($q) => $q->where('name', $existing)))
                ->get()
                ->each(fn (Role $role) => $role->givePermissionTo($permission));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Izin dibiarkan: mencabutnya bisa mengunci peran yang sudah diatur di halaman Roles.
        Schema::dropIfExists('unproven_payments');
    }
};
