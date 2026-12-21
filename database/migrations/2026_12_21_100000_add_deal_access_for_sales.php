<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * User sales yang hanya melihat deal tertentu: deal yang dipilih di User
 * Management (deal_user), aktif bila only_assigned_deals dicentang. Peran
 * "Sales Terbatas" hanya punya izin lihat advance, quotation, invoice, dan
 * project; peran yang sudah ada (termasuk Sales) tidak diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('deal_user')) {
            Schema::create('deal_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('deal_id')->constrained('deals')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['deal_id', 'user_id']);
            });
        }

        if (! Schema::hasColumn('users', 'only_assigned_deals')) {
            Schema::table('users', fn (Blueprint $table) => $table->boolean('only_assigned_deals')->default(false));
        }

        $tables = config('permission.table_names');

        if (! Schema::hasTable($tables['roles'] ?? 'roles') || ! Schema::hasTable($tables['permissions'] ?? 'permissions')) {
            return;
        }

        $guard = config('auth.defaults.guard', 'web');
        $names = collect(['advance', 'quotation', 'invoice', 'project'])
            ->flatMap(fn (string $entity) => ["view_any_{$entity}", "view_{$entity}"])
            ->all();

        foreach ($names as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => $guard]);
        }

        Role::firstOrCreate(['name' => 'Sales Terbatas', 'guard_name' => $guard])->givePermissionTo($names);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Peran dibiarkan: bisa sudah dipakai user. Tabel dan kolom dibuang.
        Schema::dropIfExists('deal_user');

        if (Schema::hasColumn('users', 'only_assigned_deals')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('only_assigned_deals'));
        }
    }
};
