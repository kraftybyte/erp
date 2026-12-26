<?php

namespace Tests\Feature;

use App\Filament\Resources\AdvanceResource\Pages\ListAdvances;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Invoice;
use App\Models\User;
use App\Services\ReportPdfBuilder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Export PDF: tombolnya mengunduh PDF, dan angkanya cocok dengan invoice-nya. */
class ReportPdfTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    /** @var array<int, array<string, mixed>> */
    private array $sections = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->user('super_admin');
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        View::composer('pdf.report', function ($view) {
            $this->sections = $view->getData()['sections'];
        });
    }

    public static function lists(): array
    {
        return [
            'invoice tabel'  => [ListInvoices::class, 'exportPdf', 'Invoice'],
            'invoice unpaid' => [ListInvoices::class, 'exportUnpaidPdf', 'Tagihan Belum Dibayar'],
            'expense'        => [ListExpenses::class, 'exportPdf', 'Expense'],
            'advance'        => [ListAdvances::class, 'exportPdf', 'Advance'],
            'karyawan'       => [ListEmployees::class, 'exportPdf', 'Data Karyawan'],
        ];
    }

    #[DataProvider('lists')]
    public function test_tombol_export_mengunduh_pdf(string $page, string $action, string $name): void
    {
        $test = Livewire::test($page)->callAction($action)->assertHasNoActionErrors();
        $file = $test->effects['download'];

        $this->assertSame($name . ' ' . now()->format('Y-m-d') . '.pdf', $file['name']);
        $this->assertStringStartsWith('%PDF', base64_decode($file['content']));
    }

    public function test_tagihan_belum_dibayar_dipisah_dan_totalnya_cocok(): void
    {
        $untouched = $this->invoice(10_000_000, 0, 'PT Contoh Abadi');
        $partial   = $this->invoice(6_000_000, 2_000_000, 'PT. CONTOH ABADI');
        $small     = $this->invoice(5_000_000, 4_900_000, 'Toko Lain');
        $paid      = $this->invoice(3_000_000, 3_000_000, 'Toko Lain', 'paid');

        $ids = [$untouched->id, $partial->id, $small->id, $paid->id];
        app(ReportPdfBuilder::class)->unpaidInvoices(Invoice::whereIn('id', $ids));

        $section = $this->sections[0];
        $this->assertEquals(14_100_000, $section['total']);
        $this->assertEquals([10_000_000, 4_100_000], array_column($section['parts'], 'value'));
        $this->assertSame([$untouched->uuid], array_column($section['tables'][0]['rows'], 0));
        $this->assertSame([$partial->uuid, $small->uuid], array_column($section['tables'][1]['rows'], 0));

        // Beda penulisan nama perusahaan tetap satu klien.
        $this->assertEquals([[10_000_000, 4_000_000], [0, 100_000]], array_column($section['bars'][0]['rows'], 'values'));

        // Sisa kecil tidak disarankan untuk langsung ditagih.
        $this->assertSame([$untouched->uuid, $partial->uuid], array_column($section['lists'][0]['items'], 1));
        $this->assertSame([$small->uuid], array_column($section['lists'][1]['items'], 1));
    }

    public function test_laporan_invoice_tanpa_proforma_dan_yang_dibatalkan(): void
    {
        $invoices = collect([
            $this->invoice(10_000_000, 4_000_000, 'PT A'),
            $this->invoice(1_000_000, 0, 'PT A', 'cancelled'),
            $this->invoice(2_000_000, 0, 'PT A', type: 'estimate'),
        ]);
        app(ReportPdfBuilder::class)->invoices(Invoice::whereIn('id', $invoices->pluck('id'))->get());

        $this->assertEquals(10_000_000, $this->sections[0]['total']);
        $this->assertEquals([4_000_000, 6_000_000], array_column($this->sections[0]['parts'], 'value'));
        $this->assertCount(1, $this->sections[0]['tables'][0]['rows']);
    }

    public function test_faktur_dan_penyusutan_pdf_ikut_izin_shield(): void
    {
        foreach (['/faktur/2001-02/pdf', '/aset/penyusutan/2026?format=pdf'] as $url) {
            $this->actingAs($this->user)->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->actingAs($this->user())->get($url)->assertForbidden();
        }
    }

    public function test_folder_font_dibuat_bila_belum_ada_di_server(): void
    {
        $dir = sys_get_temp_dir() . '/font-' . Str::random(8);
        config(['dompdf.options.font_dir' => $dir, 'dompdf.options.font_cache' => $dir]);

        try {
            $this->assertStringStartsWith('%PDF', app(ReportPdfBuilder::class)->depreciation(2026)->output());
            $this->assertNotEmpty(glob($dir . '/figtree_*.ttf'));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function user(?string $role = null): User
    {
        $user = User::forceCreate([
            'username' => 'pdf_' . Str::lower(Str::random(8)), 'firstname' => 'Tes', 'lastname' => 'PDF',
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'),
            'is_active' => true, 'push_enabled' => false,
        ]);

        return $role ? $user->assignRole($role) : $user;
    }

    private function invoice(int $total, int $paid, string $company, string $status = 'unpaid', string $type = 'sale'): Invoice
    {
        return Invoice::create([
            'uuid' => 'TES/PDF-' . Str::upper(Str::random(6)), 'user_id' => $this->user->id, 'type' => $type,
            'type_payment' => 'full_payment', 'status' => $status, 'grand_total' => $total, 'total' => $total, 'paid' => $paid,
            'date' => '2001-02-05', 'due_date' => '2001-02-20', 'nama_perusahaan' => $company, 'nama_pic' => '-',
        ]);
    }
}
