<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Izin Shield halaman Nota vs Mutasi, untuk peran yang sudah boleh melihat Pembayaran tanpa bukti. */
return new class extends Migration
{
    public function up(): void
    {
        $guard      = config('auth.defaults.guard', 'web');
        $permission = Permission::firstOrCreate(['name' => 'page_NotaMutasi', 'guard_name' => $guard]);

        Role::where('guard_name', $guard)
            ->where(fn ($query) => $query->where('name', 'super_admin')->orWhereHas('permissions', fn ($q) => $q->where('name', 'view_any_unproven::payment')))
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Izin dibiarkan: mencabutnya bisa mengunci peran yang sudah diatur di halaman Roles.
    }
};
