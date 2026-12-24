<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\AbsenceResource;
use App\Filament\Resources\AssetResource;
use App\Filament\Resources\PurchaseRequestResource;
use App\Filament\Resources\TaskResource;
use App\Filament\Widgets\AnnouncementWidget;
use App\Models\Absence;
use App\Models\User;
use App\Services\ProjectProfit;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Semua resource, halaman, dan widget ERP diatur dari Settings → Roles, bukan nama peran di kode. */
class ShieldCoverageTest extends TestCase
{
    use DatabaseTransactions;

    /** Terbuka untuk semua yang login: beranda dan profil sendiri. */
    private const OPEN_PAGES = [Dashboard::class, \Jeffgreco13\FilamentBreezy\Pages\MyProfilePage::class];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_tanpa_izin_semua_resource_halaman_dan_widget_tertutup(): void
    {
        $this->actingAs($this->userWith([]));
        $panel = Filament::getPanel('admin');
        $open  = [];

        foreach ($panel->getResources() as $resource) {
            $resource::canViewAny() && $open[] = $resource;
        }
        foreach ($panel->getPages() as $page) {
            ! in_array($page, self::OPEN_PAGES, true) && $page::canAccess() && $open[] = $page;
        }
        foreach ($panel->getWidgets() as $widget) {
            $widget::canView() && $open[] = $widget;
        }

        $this->assertSame([], $open, 'Terbuka tanpa izin Shield.');
    }

    public function test_tidak_ada_nama_peran_selain_super_admin_untuk_akses(): void
    {
        $found = collect(File::allFiles(app_path()))
            ->filter(fn ($file) => preg_match('/has(Any|All)?Roles?\((?!\s*(\'super_admin\'|config\(\'filament-shield))/', $file->getContents()))
            ->map(fn ($file) => $file->getRelativePathname())->values()->all();

        $this->assertSame([], $found, 'Pakai izin Shield, bukan hasRole().');
    }

    public function test_izin_tambahan_bisa_dicentang_di_roles(): void
    {
        $resources = FilamentShield::getResources();

        foreach ([AbsenceResource::class => ['approve'], AssetResource::class => ['view_all'], PurchaseRequestResource::class => ['view_all', 'approve'], TaskResource::class => ['view_all'], \App\Filament\Resources\ProjectResource::class => ['view_profit']] as $resource => $prefixes) {
            $entity = collect($resources)->firstWhere('fqcn', $resource)['resource'];

            foreach ($prefixes as $prefix) {
                $this->assertContains($prefix, $resource::getPermissionPrefixes());
                $this->assertTrue(Permission::where('name', "{$prefix}_{$entity}")->exists(), "{$prefix}_{$entity} belum dibuat migrasi.");
            }
        }
    }

    public function test_absensi_orang_lain_tidak_bisa_dibuka_lewat_url_tanpa_izin(): void
    {
        $owner   = $this->userWith([]);
        $absence = Absence::create(['user_id' => $owner->id, 'category' => 'wfa', 'description' => 'Tes', 'start_time' => today(), 'end_time' => today(), 'approval_status' => 'pending']);
        $url     = AbsenceResource::getUrl('edit', ['record' => $absence]);

        $this->actingAs($this->userWith(['view_any_absence', 'update_absence']))->get($url)->assertNotFound();
        $this->flushSession();
        $this->actingAs($this->userWith(['view_any_absence', 'update_absence', 'approve_absence']))->get($url)->assertSuccessful();
    }

    public function test_cakupan_data_mengikuti_izin(): void
    {
        foreach ([AssetResource::class => 'view_all_asset', PurchaseRequestResource::class => 'view_all_purchase::request', TaskResource::class => 'view_all_task', AbsenceResource::class => 'approve_absence'] as $resource => $permission) {
            $all = $resource::getModel()::query()->toSql();

            $this->actingAs($this->userWith([]));
            $this->assertNotSame($all, $resource::getEloquentQuery()->toSql());
            $this->actingAs($this->userWith([$permission]));
            $this->assertSame($all, $resource::getEloquentQuery()->toSql());
        }
    }

    public function test_peran_lama_tidak_kehilangan_akses(): void
    {
        foreach (['Director', 'Finance'] as $name) {
            $user = $this->userWith([], Role::findByName($name));

            foreach (['approve_absence', 'view_all_asset', 'view_all_purchase::request', 'view_all_task'] as $permission) {
                $this->assertTrue($user->can($permission), "{$name}: {$permission}");
            }
            $this->assertTrue(ProjectProfit::visibleTo($user));
        }

        $this->assertFalse($this->userWith([], Role::findByName('Director'))->can('approve_purchase::request'));

        $staff = $this->userWith([], Role::findByName('Staff'));
        $this->assertFalse(ProjectProfit::visibleTo($staff));
        $this->actingAs($staff);
        $this->assertTrue(AnnouncementWidget::canView());
        $this->get('/admin')->assertSuccessful()->assertSeeLivewire(AnnouncementWidget::class);
    }

    /** @param array<int, string> $permissions */
    private function userWith(array $permissions, ?Role $role = null): User
    {
        $role ??= Role::create(['name' => 'Tes Cakupan ' . Str::random(8), 'guard_name' => 'web'])
            ->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::forceCreate([
            'username'          => 'sc_' . Str::lower(Str::random(8)),
            'firstname'         => 'Tes',
            'lastname'          => 'Cakupan',
            'email'             => Str::lower(Str::random(10)) . '@example.test',
            'password'          => bcrypt('rahasia'),
            'is_active'         => true,
            'push_enabled'      => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }
}
