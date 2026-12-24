<?php

namespace Tests\Feature;

use App\Filament\Pages\NotaMutasi;
use App\Filament\Resources\UnprovenPaymentResource\Pages\ListUnprovenPayments;
use App\Models\Advance;
use App\Models\BankMutation;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\Realisasi;
use App\Models\Transaction;
use App\Models\UnprovenPayment;
use App\Models\User;
use App\Services\MonthlyMatch;
use App\Services\ReportPeriod;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Struk dari Pembayaran tanpa bukti ke expense/advance, dan halaman Mutasi vs Nota. */
class NotaMutasiTest extends TestCase
{
    use DatabaseTransactions;

    // Bulan tanpa data lain di database lokal.
    private const MONTH = '2019-03';

    private User $finance;

    private PaymentAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::fake();
        Storage::fake('public');

        $this->finance = $this->user('Finance');
        $this->actingAs($this->finance);
        $this->bank = PaymentAccount::create(['name' => 'Bank Uji', 'account_holder' => 'Uji', 'initial_balance' => 10_000_000, 'is_active' => true]);
    }

    public function test_struk_masuk_expense_sekaligus_mencatat_mutasinya(): void
    {
        $payment = $this->unproven(350_000);

        $this->upload($payment, ['as' => 'expense', 'category' => 'Transport', 'name' => 'Bensin', 'receipt_date' => '2019-03-08'])->assertHasNoTableActionErrors();

        $expense = Expense::latest('id')->first();
        $this->assertSame(['Bensin', 'Transport', 'Dibayarkan', '2019-03-08', 350_000.0], [$expense->keterangan_expense, $expense->category, $expense->status, $expense->submission_date->toDateString(), (float) $expense->paid]);
        Storage::disk('public')->assertExists($expense->attachment);
        $this->assertSame('2019-03-10', Transaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->sole()->transaction_date->toDateString());
        $this->assertEquals(9_650_000, $this->bank->fresh()->current_balance);
        $this->assertNull($payment->fresh());

        $month = $this->month();
        $this->assertSame('mutasi', $month['nota']->sole()['status']);
        $this->assertTrue($month['balanced']);
    }

    public function test_struk_masuk_advance_tidak_menghitung_uang_dua_kali(): void
    {
        // Dibayar di depan: uangnya sudah tercatat, nota hanya dikaitkan.
        $paid = $this->advance(['paid' => 1_000_000, 'status' => Advance::STATUS_DIBAYARKAN]);
        $this->upload($this->unproven(200_000), ['as' => 'advance', 'advance_id' => $paid->id, 'name' => 'Cat', 'receipt_date' => '2019-03-09'])->assertHasNoTableActionErrors();

        $item = Realisasi::where('advance_id', $paid->id)->sole()->items()->sole();
        $this->assertSame([200_000.0, 1], [(float) $item->subtotal, $item->files()->count()]);
        $this->assertEquals(10_000_000, $this->bank->fresh()->current_balance);
        $this->assertSame(['nota', $item->id], [($target = BankMutation::where('payment_account_id', $this->bank->id)->sole()->targets[0])['type'], $target['id']]);

        // Plafon (belum dibayar): transfer ini pembayarannya, walau setting Kas Kecil mati.
        $plafon = $this->advance(['pay_parallel' => true, 'status' => Advance::STATUS_DISETUJUI]);
        $this->upload($this->unproven(300_000), ['as' => 'advance', 'advance_id' => $plafon->id, 'name' => 'Kayu', 'receipt_date' => '2019-03-09'])->assertHasNoTableActionErrors();
        $this->assertEquals(300_000, $plafon->fresh()->paid);
        $this->assertEquals(9_700_000, $this->bank->fresh()->current_balance);
    }

    public function test_gagal_dicatat_tidak_meninggalkan_nota_atau_file(): void
    {
        $plafon  = $this->advance(['amount' => 100_000, 'pay_parallel' => true, 'status' => Advance::STATUS_DISETUJUI]);
        $payment = $this->unproven(900_000);
        // Mutasinya baru saja dicatat orang lain.
        BankMutation::create(['payment_account_id' => $this->bank->id, 'fingerprint' => $payment->fingerprint, 'mutation_date' => '2019-03-10', 'direction' => 'out', 'amount' => 900_000, 'description' => 'x', 'targets' => [], 'upload' => 'x']);

        $this->upload($payment, ['as' => 'advance', 'advance_id' => $plafon->id, 'name' => 'Kayu', 'receipt_date' => '2019-03-09'])->assertNotified('Struk belum tersimpan');

        $this->assertNotNull($payment->fresh());
        $this->assertSame([0, Advance::STATUS_DISETUJUI], [Realisasi::where('advance_id', $plafon->id)->count(), $plafon->fresh()->status]);
        $this->assertSame([], Storage::disk('public')->allFiles("realisasi/{$plafon->id}"));

        // Tanpa file, tanpa tujuan, atau bertanggal besok: ditolak.
        Livewire::test(ListUnprovenPayments::class)
            ->callTableAction('receipt', $payment, data: ['name' => 'X', 'receipt_date' => today()->addDay()->toDateString()])
            ->assertHasTableActionErrors(['file', 'as', 'receipt_date']);
    }

    public function test_sebulan_dirinci_yang_tidak_cocok_dan_ada_tidaknya_di_mutasi(): void
    {
        $advance = $this->advance(['paid' => 1_000_000, 'status' => Advance::STATUS_DIBAYARKAN]);
        $payout  = $this->transaction('out', 1_000_000, 'advance', $advance->id);
        app(\App\Services\RealisasiService::class)->createBatch($advance, ['uploaded_by' => $this->finance->id], [['name' => 'Cat', 'price' => 600_000, 'receipt_date' => '2019-03-12']]);
        $this->transaction('in', 100_000, 'advance_return', $advance->id);
        BankMutation::create(['payment_account_id' => $this->bank->id, 'fingerprint' => Str::random(20), 'mutation_date' => '2019-03-05', 'direction' => 'out', 'amount' => 1_000_000, 'description' => 'TRSF ADVANCE', 'targets' => [['type' => 'advance', 'id' => $advance->id, 'amount' => 1_000_000, 'transaction_id' => $payout->id]], 'upload' => 'x']);

        $matched = $this->expense(50_000);
        $this->transaction('out', 50_000, 'expense', $matched->id);
        $unpaid = $this->expense(70_000);

        $invoice = Invoice::query()->first() ?? $this->markTestSkipped('Butuh satu invoice lokal.');
        $this->transaction('in', 800_000, 'invoice', $invoice->id);
        $open = $this->unproven(25_000);
        foreach (['petty_cash' => 40_000, 'bank_fee' => 6_500] as $type => $amount) {
            BankMutation::create(['payment_account_id' => $this->bank->id, 'fingerprint' => Str::random(20), 'mutation_date' => '2019-03-06', 'direction' => 'out', 'amount' => $amount, 'description' => $type, 'targets' => [['type' => $type, 'amount' => $amount]], 'upload' => 'x']);
        }

        $month = $this->month();

        // Mutasi 1.000.000 + 25.000 + petty cash 40.000 − kembali 100.000; biaya bank tidak ikut. Nota 600.000 + 50.000 + 70.000.
        $this->assertEquals(['nota' => 720_000, 'mutasi' => 965_000, 'difference' => 245_000, 'unproven' => 25_000, 'unmatched' => 120_000], $month['figures']);
        $this->assertFalse($month['balanced']);
        $this->assertSame(["advance:{$advance->id}", "expense:{$unpaid->id}", "expense:{$matched->id}", 'lain:Petty cash', "tanpa-bukti:{$open->id}"], $month['differences']->pluck('key')->all());
        $this->assertEquals($month['figures']['difference'], $month['differences']->sum('difference'), 'Rinciannya menjumlah tepat ke selisih bulan itu.');

        $status = $month['nota']->mapWithKeys(fn (array $row) => [$row['key'] => $row['status']]);
        $this->assertSame(['advance', 'erp', 'belum'], [$status["advance:{$advance->id}"], $status["expense:{$matched->id}"], $status["expense:{$unpaid->id}"]]);
        $this->assertSame([800_000.0, $invoice->id], [$month['in']->sole()['amount'], $month['in']->sole()['invoice']->id]);

        $page = Livewire::withQueryParams(['bulan' => self::MONTH])->test(NotaMutasi::class)
            ->assertSee('Belum balance')->assertSee('Rp 245.000')->assertSee("Advance #{$advance->id}");
        $page->set('tab', 'nota')->assertSee('Lewat transfer advance');
        $page->set('tab', 'keluar')->assertSee($open->description);
        $page->set('tab', 'masuk')->assertSee($invoice->uuid);
        $page->set('tab', 'nota')->set('belumAda', true)->assertDontSee('Lewat transfer advance')->assertSee('Belum dicocokkan ke mutasi');
        $page->call('geserBulan', 1)->assertSee('April 2019')->set('bulan', 'ngawur')->assertSet('bulan', now()->format('Y-m'));
    }

    public function test_halaman_lewat_izin_shield(): void
    {
        $this->assertTrue(NotaMutasi::canAccess());
        $this->actingAs($this->user('Staff'));
        $this->assertFalse(NotaMutasi::canAccess());
    }

    private function month(): array
    {
        $first = Carbon::parse(self::MONTH . '-01');

        return app(MonthlyMatch::class)->month(ReportPeriod::between($first, $first->copy()->endOfMonth()));
    }

    private function upload(UnprovenPayment $payment, array $data): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(ListUnprovenPayments::class)
            ->callTableAction('receipt', $payment, data: $data + ['file' => [UploadedFile::fake()->image('struk.jpg', 300, 500)]]);
    }

    private function unproven(int $amount): UnprovenPayment
    {
        return UnprovenPayment::create(['payment_account_id' => $this->bank->id, 'fingerprint' => Str::random(20), 'mutation_date' => '2019-03-10', 'amount' => $amount, 'description' => 'TRSF ' . Str::upper(Str::random(8))]);
    }

    private function transaction(string $type, int $amount, string $reference, int $id): Transaction
    {
        return Transaction::create(['payment_account_id' => $this->bank->id, 'type' => $type, 'amount' => $amount, 'reference_type' => $reference, 'reference_id' => $id, 'transaction_date' => '2019-03-05', 'category' => 'operational', 'description' => "Uji {$reference}"]);
    }

    private function advance(array $extra): Advance
    {
        return Advance::create($extra + ['user_id' => $this->finance->id, 'submission_date' => '2019-03-01', 'category' => 'Project Support', 'keterangan_advance' => 'Produksi', 'amount' => 1_000_000])->fresh();
    }

    private function expense(int $amount): Expense
    {
        return Expense::create(['user_id' => $this->finance->id, 'submission_date' => '2019-03-06', 'category' => 'Transport', 'keterangan_expense' => 'Uji ' . Str::random(5), 'amount' => $amount, 'status' => 'Disetujui']);
    }

    private function user(string $role): User
    {
        $user = User::forceCreate([
            'username' => 'nm_' . Str::lower(Str::random(8)), 'firstname' => 'Uji', 'lastname' => $role,
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'), 'is_active' => true, 'push_enabled' => false,
        ]);

        return $user->assignRole($role);
    }
}
