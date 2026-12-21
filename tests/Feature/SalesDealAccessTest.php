<?php

namespace Tests\Feature;

use App\Filament\Resources\AdvanceResource;
use App\Filament\Resources\AdvanceResource\Pages\ListAdvances;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\ProjectResource;
use App\Filament\Resources\QuotationResource;
use App\Filament\Resources\QuotationResource\Pages\ListQuotations;
use App\Models\Advance;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\Quotation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * User sales "hanya lihat deal tertentu" (User Management) dengan role Sales
 * Terbatas: hanya menu advance, quotation, invoice, project, hanya data dari
 * deal yang dipilih, dan tidak bisa membuka data deal lain lewat URL/PDF.
 */
class SalesDealAccessTest extends TestCase
{
    use DatabaseTransactions;

    /** @var array<string, array{deal: Deal, project: Project, quotation: Quotation, invoice: Invoice, advance: Advance}> */
    private array $data = [];

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $owner = $this->user('Pengaju');
        foreach (['mine', 'other'] as $key) {
            $deal    = Deal::forceCreate(['nama_perusahaan' => "PT Sales {$key} " . Str::random(4), 'nama_pic' => 'Rina', 'alamat' => 'Jl. Tes']);
            $project = Project::create(['nama_project' => "Booth {$key}", 'deal_id' => $deal->id, 'status' => 'in_progress']);

            $this->data[$key] = [
                'deal'      => $deal,
                'project'   => $project,
                // Quotation dari form tidak menyimpan deal_id: dicocokkan lewat nama perusahaan deal-nya.
                'quotation' => Quotation::create(['nama_perusahaan' => $deal->nama_perusahaan, 'uuid' => '#TES/' . Str::upper(Str::random(8)), 'status' => 'Pending', 'date' => now(), 'due_date' => now()->addWeek()]),
                'invoice'   => Invoice::create([
                    'deal_id' => $deal->id, 'uuid' => '#TES/' . Str::upper(Str::random(8)), 'user_id' => $owner->id, 'type' => 'sale',
                    'nama_perusahaan' => $deal->nama_perusahaan, 'date' => now()->toDateString(), 'due_date' => now()->addDays(14)->toDateString(),
                    'subtotal' => 1_000_000, 'total_discount' => 0, 'total_vat' => 0, 'grand_total' => 1_000_000, 'paid' => 0,
                ]),
                'advance'   => Advance::create(['user_id' => $owner->id, 'project_id' => $project->id, 'submission_date' => now(), 'category' => 'Produksi', 'keterangan_advance' => 'Tes', 'amount' => 500_000, 'paid' => 0, 'status' => Advance::STATUS_PENDING]),
            ];
        }

        $this->sales = $this->user('Sales');
        $this->sales->assignRole('Sales Terbatas');
        $this->sales->update(['only_assigned_deals' => true]);
        $this->sales->assignedDeals()->attach($this->data['mine']['deal']);
        $this->actingAs($this->sales);
    }

    public function test_hanya_empat_menu_yang_terlihat(): void
    {
        $resources = collect(Filament::getResources())->filter(fn (string $resource) => $resource::canViewAny())->values()->all();

        $this->assertEqualsCanonicalizing([AdvanceResource::class, QuotationResource::class, InvoiceResource::class, ProjectResource::class], $resources);
        $pages = collect(Filament::getPages())->filter(fn (string $page) => $page::canAccess())->values()->all();
        $this->assertEqualsCanonicalizing([\App\Filament\Pages\Dashboard::class, \Jeffgreco13\FilamentBreezy\Pages\MyProfilePage::class], $pages, 'Hanya dashboard (tanpa widget) dan profil sendiri.');
        $this->assertSame([], (new \App\Filament\Pages\Dashboard())->getWidgets(), 'Widget tugas/agenda tidak tampil.');
    }

    public function test_hanya_data_dari_deal_yang_dipilih(): void
    {
        foreach (['quotation' => QuotationResource::class, 'invoice' => InvoiceResource::class, 'project' => ProjectResource::class, 'advance' => AdvanceResource::class] as $key => $resource) {
            $ids = $resource::getEloquentQuery()->pluck('id')->all();
            $this->assertContains($this->data['mine'][$key]->id, $ids, $key);
            $this->assertNotContains($this->data['other'][$key]->id, $ids, $key);

            $this->assertTrue($this->sales->can('view', $this->data['mine'][$key]), "lihat {$key} deal-nya");
            $this->assertFalse($this->sales->can('view', $this->data['other'][$key]), "{$key} deal lain");
            $this->assertFalse($this->sales->can('update', $this->data['mine'][$key]), "tidak bisa mengubah {$key}");
        }

        Livewire::test(ListAdvances::class)
            ->assertCanSeeTableRecords([$this->data['mine']['advance']])
            ->assertCanNotSeeTableRecords([$this->data['other']['advance']]);
        Livewire::test(ListQuotations::class)
            ->assertCanSeeTableRecords([$this->data['mine']['quotation']])
            ->assertCanNotSeeTableRecords([$this->data['other']['quotation']]);

        $this->get(route('quotation.download', $this->data['other']['quotation']))->assertForbidden();
        $this->get(route('invoices.download', $this->data['other']['invoice']))->assertForbidden();
        $this->get(QuotationResource::getUrl('edit', ['record' => $this->data['other']['quotation']]))->assertNotFound();
        $this->get(QuotationResource::getUrl('edit', ['record' => $this->data['mine']['quotation']]))->assertForbidden();
        $this->get(AdvanceResource::getUrl('view', ['record' => $this->data['other']['advance']]))->assertNotFound();
    }

    public function test_dicentang_tanpa_deal_tidak_melihat_apa_pun_dan_user_biasa_tidak_berubah(): void
    {
        $this->sales->assignedDeals()->detach();
        $empty = $this->sales->fresh();
        $this->actingAs($empty);
        $this->assertSame([], $empty->limitedDealIds());
        $this->assertSame(0, QuotationResource::getEloquentQuery()->whereIn('id', [$this->data['mine']['quotation']->id])->count());

        $regular = $this->user('Biasa');
        $this->assertNull($regular->limitedDealIds());
        $this->assertTrue($regular->canSeeDeal($this->data['other']['deal']->id));
    }

    private function user(string $name): User
    {
        return User::forceCreate([
            'username' => 'sl_' . Str::lower(Str::random(8)), 'firstname' => 'Tes', 'lastname' => $name,
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'), 'is_active' => true, 'push_enabled' => false,
            'email_verified_at' => now(),
        ]);
    }
}
