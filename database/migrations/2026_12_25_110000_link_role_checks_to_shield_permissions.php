<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Akses yang dulu ditulis sebagai nama peran di kode (absensi, aset, purchase
 * request, task, laba project) dan widget Dashboard kini lewat izin Shield.
 * Peran yang sudah punya aksesnya diberi izinnya, supaya tidak ada yang
 * kehilangan akses setelah deploy.
 */
return new class extends Migration
{
    private const GRANTS = [
        'approve_absence'            => ['Director', 'Finance', 'Head'],
        'view_all_asset'             => ['Director', 'Finance'],
        'view_all_purchase::request' => ['Director', 'Finance'],
        'approve_purchase::request'  => ['Finance'],
        'view_all_task'              => ['Director', 'Finance'],
        'create_task'                => ['Director', 'Head'],
        'view_profit_project'        => ['Director', 'Finance'],
        'page_ManageIntegrations'    => [],
    ];

    /** Widget yang tampil di Dashboard semua orang. */
    private const WIDGETS = ['widget_AnnouncementWidget', 'widget_TaskTodayWidget', 'widget_TaskWidget', 'widget_Calendar'];

    public function up(): void
    {
        $tables = config('permission.table_names');

        if (! Schema::hasTable($tables['roles'] ?? 'roles') || ! Schema::hasTable($tables['permissions'] ?? 'permissions')) {
            return;
        }

        $guard = config('auth.defaults.guard', 'web');
        $names = [...array_keys(self::GRANTS), ...self::WIDGETS];

        foreach ($names as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => $guard]);
        }

        Role::where('guard_name', $guard)->get()->each(fn (Role $role) => $role->givePermissionTo(
            $role->name === 'super_admin'
                ? $names
                : [...array_keys(array_filter(self::GRANTS, fn (array $roles) => in_array($role->name, $roles, true))), ...self::WIDGETS]
        ));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Izin dibiarkan: mencabutnya bisa mengunci peran yang sudah diatur di halaman Roles.
    }
};
