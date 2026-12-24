<?php

namespace Tests\Feature;

use App\Filament\Pages\Setting\ManageGeneral;
use App\Filament\Resources\AdvanceResource\Pages\RealisasiAdvance;
use App\Filament\Resources\ExpenseResource\Pages\CreateExpense;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Models\Advance;
use App\Models\BankMutation;
use App\Models\Expense;
use App\Models\PaymentAccount;
use App\Models\Realisasi;
use App\Models\Transaction;
use App\Models\UnprovenPayment;
use App\Models\User;
use App\Services\AdvanceParallel;
use App\Services\BankStatement\MutationMatcher;
use App\Services\BankStatement\MutationRecorder;
use App\Services\KasKecil;
use App\Services\Payout;
use App\Services\RealisasiService;
use App\Settings\GeneralSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Nota memotong Kas Kecil: advance hanya plafon, uang keluar per nota pada
 * tanggal struknya, dan saldo selalu sama dengan nota yang ada.
 */
class KasKecilNotaTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private User $finance;

    private PaymentAccount $box;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::fake();

        $this->owner   = $this->user('Staff');
        $this->finance = $this->user('Finance');
        PaymentAccount::kasKecil()->update(['is_active' => false]);
        $this->box = $this->account('Kas Kecil Tes', PaymentAccount::TYPE_KAS_KECIL, 'Pemegang');
        $this->setting(true);
    }

    public function test_nota_dipotong_pada_tanggal_struk_dan_mengikuti_perubahannya(): void
    {
        $advance = $this->advance(2_000_000);
        $this->assertTrue($advance->pay_parallel, 'Advance baru hanya plafon.');

        $batch = $this->batch($advance, 500_000, ['receipt_date' => today()->subDays(5)->toDateString(), 'receipt_time' => '14:35']);
        $cut   = $this->cuts($advance)->sole();

        $this->assertSame([$this->box->id, 'out', today()->subDays(5)->toDateString(), '14:35:00'], [$cut->payment_account_id, $cut->type, $cut->transaction_date->toDateString(), $cut->fresh()->transaction_time]);
        $this->assertBalance(9_500_000);
        $advance->refresh();
        $this->assertEquals(500_000, $advance->paid);
        $this->assertSame('exact_match', app(RealisasiService::class)->evaluateStatus($advance)['status']);
        $this->assertSame(0.0, AdvanceParallel::owed($advance));

        // Tanpa tanggal struk: tanggal dikirim.
        $second = $this->batch($advance, 200_000);
        $this->assertSame(today()->toDateString(), $this->cuts($advance)->last()->transaction_date->toDateString());

        // Tanggal, lalu nominal diubah.
        $item = $batch->items()->sole();
        app(RealisasiService::class)->updateBatch($batch, null, [$item->id => ['name' => 'Kabel', 'receipt_date' => today()->subDays(9)->toDateString()]]);
        $this->assertSame(today()->subDays(9)->toDateString(), $cut->fresh()->transaction_date->toDateString());
        app(RealisasiService::class)->updateItem($item->fresh(), ['price' => 650_000]);
        $this->assertBalance(10_000_000 - 850_000);
        $this->assertEquals(850_000, $advance->fresh()->paid);

        // Ternyata ditransfer langsung dari bank: Kas Kecil kembali, jadi belum dibayar.
        app(RealisasiService::class)->updateBatch($batch->fresh(), null, [], box: null);
        $this->assertBalance(9_800_000);
        $this->assertEqualsWithDelta(650_000, AdvanceParallel::owed($advance->fresh()), 1);

        app(RealisasiService::class)->updateBatch($batch->fresh(), null, [], box: $this->box->id);
        $this->assertBalance(9_150_000);

        app(RealisasiService::class)->deleteBatch($second->fresh());
        app(RealisasiService::class)->deleteBatch($batch->fresh());
        $this->assertBalance(10_000_000);
        $advance->refresh();
        $this->assertSame([Advance::STATUS_DISETUJUI, 0.0, null], [$advance->status, (float) $advance->paid, $advance->paid_at]);

        // Advance dihapus dan dipulihkan.
        $this->batch($advance, 300_000);
        $advance->fresh()->delete();
        $this->assertBalance(10_000_000);
        Advance::withTrashed()->find($advance->id)->restore();
        $this->assertBalance(9_700_000);
    }

    /** Plafon hanya acuan: setiap nota masuk dan memotong tanpa persetujuan kelebihan. */
    public function test_nota_melewati_plafon_tetap_memotong(): void
    {
        $advance = $this->advance(1_000_000);
        $this->batch($advance, 700_000);
        $this->batch($advance, 800_000);
        $this->batch($advance, 250_000);

        $this->assertBalance(8_250_000);
        $this->assertEquals(1_750_000, $advance->fresh()->paid);
        $this->assertTrue($advance->fresh()->canRealisasi());
        $this->assertSame('exact_match', app(RealisasiService::class)->evaluateStatus($advance->fresh())['status']);

        $this->actingAs($this->finance);
        Livewire::test(RealisasiAdvance::class, ['record' => $advance->fresh()])->assertActionHidden('approveOverrun')->assertDontSee('Belum dipotong dari');

        // Setting mati: aturan lama, kelebihan menunggu persetujuan.
        $this->setting(false);
        $old = $this->advance(100_000, ['pay_parallel' => true]);
        $this->batch($old, 150_000);
        $this->assertSame('over_run', app(RealisasiService::class)->evaluateStatus($old->fresh())['status']);
    }

    public function test_uang_yang_sudah_dibayar_tidak_dipotong_dua_kali(): void
    {
        $bank = $this->account('Bank Tes', PaymentAccount::TYPE_BANK, 'PT');

        // Plafon yang sebagian sudah ditransfer dari bank.
        $advance = $this->advance(3_000_000);
        app(Payout::class)->advance($advance, 1_000_000, $bank, $this->finance);
        $this->batch($advance, 1_000_000);
        $this->assertBalance(10_000_000);
        $this->assertEquals(1_000_000, $advance->fresh()->paid);

        // Advance lama yang dibayar di depan.
        $this->setting(false);
        $old = $this->advance(2_000_000);
        app(Payout::class)->advance($old, 2_000_000, $bank, $this->finance);
        $this->setting(true);
        $this->batch($old, 500_000);
        $this->assertFalse($old->fresh()->pay_parallel);
        $this->assertBalance(10_000_000);
        $this->assertEquals(2_000_000, $old->fresh()->paid);
    }

    public function test_setting_mati_atau_kas_kecil_tidak_pasti_tidak_memotong(): void
    {
        $this->setting(false);
        $advance = $this->advance(1_000_000, ['pay_parallel' => true]);
        $this->batch($advance, 100_000);
        $this->assertBalance(10_000_000);

        // Dua Kas Kecil: dipakai yang nama pemegangnya sama dengan pengaju, selain itu Finance memilih.
        $this->setting(true);
        $this->account('Kas Kecil Lain', PaymentAccount::TYPE_KAS_KECIL, 'Orang Lain');
        $this->assertNull(KasKecil::defaultFor($this->owner));
        $this->box->update(['account_holder' => 'Bu Tesnota']);
        $this->assertSame($this->box->id, KasKecil::defaultFor($this->owner)?->id);
        $this->assertNull(KasKecil::defaultFor($this->owner, 'Gaji'));
    }

    public function test_expense_dipotong_saat_disetujui_dan_notanya_ada(): void
    {
        $expense = $this->expense(400_000, ['attachment' => null, 'receipt_time' => '09:10']);
        $expense->update(['status' => 'Disetujui']);
        $this->assertBalance(10_000_000);

        $expense->update(['attachment' => 'expense/invoice/nota.jpg']);
        $this->assertSame('Dibayarkan', $expense->fresh()->status);
        $this->assertBalance(9_600_000);
        $payment = Transaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->sole();
        $this->assertSame([today()->subDays(3)->toDateString(), '09:10:00'], [$payment->transaction_date->toDateString(), $payment->transaction_time]);

        $expense->fresh()->update(['amount' => 450_000, 'submission_date' => today()->subDays(4)]);
        $this->assertBalance(9_550_000);
        $this->assertSame(today()->subDays(4)->toDateString(), $payment->fresh()->transaction_date->toDateString());
        $this->assertEquals(450_000, $expense->fresh()->paid);

        // Dilepas dari Kas Kecil, dihapus, dipulihkan.
        $expense->fresh()->update(['kas_kecil_id' => null]);
        $this->assertBalance(10_000_000);
        $this->assertSame('Disetujui', $expense->fresh()->status);
        $expense->fresh()->update(['kas_kecil_id' => $this->box->id]);
        $this->assertBalance(9_550_000);
        $expense->fresh()->delete();
        $this->assertBalance(10_000_000);
        Expense::withTrashed()->find($expense->id)->restore();
        $this->assertBalance(9_550_000);
        $this->assertSame(1, Transaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->count());
    }

    public function test_finance_memilih_kas_kecil_dan_memindah_expense_ke_project(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('expense/invoice/nota.jpg', 'x');
        $this->finance->givePermissionTo('create_expense');
        $this->actingAs($this->finance);

        Livewire::test(CreateExpense::class)
            ->assertFormFieldIsVisible('kas_kecil_id')
            ->assertFormSet(['kas_kecil_id' => $this->box->id]);

        // Nominal besar: disetujui tanpa Kas Kecil, dibayar lewat rekening bank.
        $large = $this->expense(9_000_000);
        Livewire::test(ListExpenses::class)->callTableAction('approve', $large, ['kas_kecil_id' => null])->assertHasNoTableActionErrors();
        $this->assertSame(['Disetujui', null], [$large->fresh()->status, $large->fresh()->kas_kecil_id]);
        $this->assertBalance(10_000_000);

        $expense = $this->expense(350_000);
        $advance = $this->advance(1_000_000);
        Livewire::test(ListExpenses::class)
            ->callTableAction('approve', $expense)->assertHasNoTableActionErrors()
            ->callTableAction('moveToAdvance', $expense, ['advance_id' => $advance->id])->assertHasNoTableActionErrors();

        $this->assertSoftDeleted($expense);
        $this->assertBalance(9_650_000);
        $item = Realisasi::where('advance_id', $advance->id)->sole()->items()->sole();
        $this->assertSame(today()->subDays(3)->toDateString(), $item->receipt_date->toDateString());
        $this->assertCount(1, $item->files);
        $this->assertEquals(350_000, $advance->fresh()->paid);
        $this->assertSame(0, Transaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->count());

        // Expense yang dibayar dari bank tidak bisa dipindah.
        app(Payout::class)->expense($large->fresh(), 9_000_000, $this->account('Bank', PaymentAccount::TYPE_BANK, 'PT'), $this->finance);
        $this->assertFalse(KasKecil::movable($large->fresh()));
        Livewire::test(ListExpenses::class)->assertTableActionHidden('moveToAdvance', $large->fresh());
    }

    public function test_modal_batch_memilih_kas_kecil_dan_setting_tersimpan(): void
    {
        $advance = $this->advance(1_000_000);
        $this->actingAs($this->finance);

        $page = Livewire::test(RealisasiAdvance::class, ['record' => $advance])
            ->call('openBatchModal')->assertSet('batchBox', (string) $this->box->id)->assertSee('Dibayar dari')
            ->set('batchItems.0.name', 'Lakban')->set('batchItems.0.price', 90_000)->set('batchItems.0.receipt_date', today()->toDateString())->set('batchItems.0.receipt_time', '08:05')
            ->call('saveBatch')->assertSee('pukul 08.05')->assertSee('Dipotong dari Kas Kecil Tes');
        $this->assertBalance(9_910_000);

        $page->call('openEditBatch', Realisasi::where('advance_id', $advance->id)->sole()->id)->set('batchBox', '')->call('saveBatch')->assertSet('status', 'unpaid');
        $this->assertBalance(10_000_000);

        // Pengaju tidak memilih rekening; memakai Kas Kecil bawaan.
        $this->actingAs($this->owner);
        Livewire::test(RealisasiAdvance::class, ['record' => $advance->fresh()])->call('openBatchModal')->assertDontSee('Dibayar dari')
            ->set('batchBox', '')->set('batchItems.0.name', 'Kabel')->set('batchItems.0.price', 10_000)->call('saveBatch');
        $this->assertBalance(9_990_000);

        $this->actingAs($this->user('super_admin'));
        $bank = $this->account('Bank Potong', PaymentAccount::TYPE_BANK, 'PT');
        Livewire::test(ManageGeneral::class)->assertFormSet(['kas_kecil_nota' => true])->fillForm(['nota_account_id' => $bank->id])->call('save')->assertHasNoFormErrors();
        app()->forgetInstance(GeneralSettings::class);
        $this->assertSame($bank->id, KasKecil::bankAccount()?->id);
    }

    /** Transfer bank yang cocok dengan nota: potongannya pindah dari Kas Kecil ke bank, tanggal nota tetap. */
    public function test_transfer_bank_memindahkan_potongan_nota_dan_tanggalnya_tetap(): void
    {
        $bank    = $this->account('Bank Tes', PaymentAccount::TYPE_BANK, 'PT');
        $vendor  = 'WARSONO' . Str::upper(Str::random(4));
        $date    = today()->subDays(6)->toDateString();
        $advance = $this->advance(1_427_313);
        $this->batch($advance, 427_313, ['name' => "Plat galvanis {$vendor}", 'receipt_date' => $date]);
        $expense = $this->expense(613_313, ['keterangan_expense' => "Tinta {$vendor}", 'submission_date' => $date]);
        $expense->update(['status' => 'Disetujui']);
        $this->assertBalance(10_000_000 - 427_313 - 613_313);

        $rows    = [$this->row(427_313, "TRSF E-BANKING DB PLAT GALVANIS {$vendor}"), $this->row(613_313, "TRSF E-BANKING DB TINTA {$vendor}")];
        $results = app(MutationMatcher::class)->match($rows, $bank);
        $this->assertSame(['sure', 'sure'], array_column($results, 'status'));
        $this->assertStringContainsString('bukan Kas Kecil', $results[0]['candidates'][0]['note']);

        $outcome = $this->record($bank, $rows, $results);
        $this->assertSame([], $outcome['failed']);
        $this->assertBalance(10_000_000);
        $this->assertEqualsWithDelta(10_000_000 - 427_313 - 613_313, (float) $bank->fresh()->current_balance, 0.01);

        $cut     = $this->cuts($advance)->sole();
        $payment = Transaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->sole();
        $this->assertSame([$bank->id, $date], [$cut->payment_account_id, $cut->transaction_date->toDateString()]);
        $this->assertSame([$bank->id, $date], [$payment->payment_account_id, $payment->transaction_date->toDateString()]);
        $this->assertSame([$cut->id, $payment->id], array_map(fn ($item) => $item['targets'][0]['transaction_id'], $outcome['recorded']));
        $this->assertEquals(427_313, $advance->fresh()->paid);

        // Diunggah ulang, atau transfer lain senilai sama: tidak dicatat atau ditawarkan lagi.
        $again = app(MutationMatcher::class)->match([$rows[0], $this->row(427_313, "TRSF E-BANKING DB PLAT GALVANIS {$vendor}")], $bank);
        $this->assertSame(['duplicate', 'none'], array_column($again, 'status'));

        // Batch diubah: tetap dari bank. Expense diubah: tidak kembali ke Kas Kecil.
        $batch = Realisasi::where('advance_id', $advance->id)->sole();
        app(RealisasiService::class)->updateBatch($batch, 'catatan', [], box: $this->box->id);
        $expense->fresh()->update(['submission_date' => today()->subDays(7)]);
        $this->assertBalance(10_000_000);
        $this->actingAs($this->finance);
        Livewire::test(RealisasiAdvance::class, ['record' => $advance->fresh()])->assertSee('Dibayar langsung dari Bank Tes');

        // Notanya dihapus: transfernya kembali ke Pembayaran tanpa bukti.
        app(RealisasiService::class)->deleteBatch($batch->fresh());
        $this->assertSame($rows[0]['key'], UnprovenPayment::where('payment_account_id', $bank->id)->sole()->fingerprint);
        $this->assertFalse(BankMutation::where('fingerprint', $rows[0]['key'])->exists());
        $this->assertEqualsWithDelta(10_000_000 - 613_313, (float) $bank->fresh()->current_balance, 0.01);
    }

    public function test_transfer_untuk_nota_di_atas_plafon_belum_dipotong_atau_sudah_dibayar(): void
    {
        $bank    = $this->account('Bank Tes', PaymentAccount::TYPE_BANK, 'PT');
        $vendor  = 'WARSONO' . Str::upper(Str::random(4));

        // Nominal besar tanpa Kas Kecil: transfernya langsung dicatat sebagai uang keluar bank.
        $advance = $this->advance(5_000_000);
        app(RealisasiService::class)->createBatch($advance, ['uploaded_by' => $this->owner->id, 'kas_kecil_id' => null], [['name' => "Videotron {$vendor}", 'price' => 4_113_313]]);
        $row = $this->row(4_113_313, "TRSF E-BANKING DB VIDEOTRON {$vendor}");
        $this->assertSame([], $this->record($bank, [$row], app(MutationMatcher::class)->match([$row], $bank))['failed']);
        $this->assertEqualsWithDelta(10_000_000 - 4_113_313, (float) $bank->fresh()->current_balance, 0.01);
        $this->assertSame('exact_match', app(RealisasiService::class)->evaluateStatus($advance->fresh())['status']);

        // Melewati plafon: langsung dipotong, lalu pindah ke bank saat mutasinya dicatat.
        $batch = $this->batch($advance, 1_213_313, ['name' => "Rangka {$vendor}"]);
        $this->assertBalance(10_000_000 - 1_213_313);
        $target = ['type' => 'nota', 'id' => $batch->items()->sole()->id, 'advance_id' => $advance->id, 'amount' => 1_213_313, 'what' => 'Rangka'];
        $this->assertSame([], app(MutationRecorder::class)->record($bank, $this->finance, [['row' => $this->row(1_213_313, "TRSF E-BANKING DB RANGKA {$vendor}"), 'targets' => [$target]]], 'tes')['failed']);
        $this->assertBalance(10_000_000);
        $this->assertEquals(5_326_626, $advance->fresh()->paid);

        // Sudah tertutup pembayaran advance: dikaitkan saja, tanpa uang keluar kedua.
        $paid = $this->advance(2_000_000);
        app(Payout::class)->advance($paid, 317_313, $bank, $this->finance);
        $item = $this->batch($paid, 317_313)->items()->sole();
        $before = (float) $bank->fresh()->current_balance;
        $linked = app(MutationRecorder::class)->record($bank, $this->finance, [['row' => $this->row(317_313, 'TRSF'), 'targets' => [['type' => 'nota', 'id' => $item->id, 'amount' => 317_313]]]], 'tes');
        $this->assertArrayNotHasKey('transaction_id', $linked['recorded'][0]['targets'][0]);
        $this->assertSame($before, (float) $bank->fresh()->current_balance);
        $this->assertNull($item->fresh()->bank_account_id);
    }

    /** Tanpa Kas Kecil: nota memotong rekening bank yang dipilih, dan mutasinya tidak memotong lagi. */
    public function test_nota_memotong_rekening_bank_langsung_tanpa_kas_kecil(): void
    {
        $this->box->update(['is_active' => false]);
        $bank  = $this->account('Bank Potong', PaymentAccount::TYPE_BANK, 'PT');
        $other = $this->account('Bank Lain', PaymentAccount::TYPE_BANK, 'PT');
        $this->setting(true, $bank->id);
        $saldo = fn (int $expected, ?PaymentAccount $account = null) => $this->assertEqualsWithDelta($expected, (float) ($account ?? $bank)->fresh()->current_balance, 0.01);
        $this->assertSame([$bank->id], array_keys(KasKecil::options()));

        $advance = $this->advance(2_000_000);
        $this->batch($advance, 427_313, ['receipt_date' => today()->subDays(4)->toDateString()]);
        $expense = $this->expense(613_313, ['kas_kecil_id' => KasKecil::defaultFor($this->owner)->id]);
        $saldo(9_572_687);
        $expense->update(['status' => 'Disetujui']);
        $saldo(8_959_374);

        // Diubah, dilepas, dipasang lagi, dihapus, dipulihkan.
        $expense->fresh()->update(['amount' => 600_313]);
        $saldo(8_972_374);
        $expense->fresh()->update(['kas_kecil_id' => null]);
        $saldo(9_572_687);
        $this->assertSame('Disetujui', $expense->fresh()->status);
        $expense->fresh()->update(['kas_kecil_id' => $bank->id]);
        $expense->fresh()->delete();
        $saldo(9_572_687);
        Expense::withTrashed()->find($expense->id)->restore();
        $saldo(8_972_374);
        $this->assertTrue(KasKecil::movable($expense->fresh()));

        // Mutasi: nota dan expense dikaitkan, petty cash hanya ditandai; saldo tetap.
        $rows    = [$this->row(427_313, 'TRSF A'), $this->row(600_313, 'TRSF B'), $this->row(5_000_313, 'TRSF E-BANKING DB PETTY CASH')];
        $results = app(MutationMatcher::class)->match($rows, $bank);
        $this->assertSame(['recorded', 'recorded', 'sure'], array_column($results, 'status'));
        $this->assertSame([], $this->record($bank, $rows, $results)['failed']);
        $saldo(8_972_374);

        // Yang sudah terbukti di bank tidak ikut berubah atau bisa dipindah.
        $this->assertNull($expense->fresh()->kas_kecil_id);
        $this->assertFalse(KasKecil::movable($expense->fresh()));
        $expense->fresh()->update(['submission_date' => today()->subDays(9)]);
        $saldo(8_972_374);

        // Transfer dari rekening lain: potongannya pindah.
        $second = $this->expense(713_313, ['kas_kecil_id' => $bank->id, 'keterangan_expense' => 'Tinta ZAMRUDINDO', 'submission_date' => today()->subDays(4)]);
        $second->update(['status' => 'Disetujui']);
        $row = $this->row(713_313, 'TRSF E-BANKING DB ZAMRUDINDO');
        $this->assertSame([], $this->record($other, [$row], app(MutationMatcher::class)->match([$row], $other))['failed']);
        $saldo(8_972_374);
        $saldo(9_286_687, $other);

        // Setting dimatikan: yang sudah memotong tidak dikembalikan saat diubah.
        $third = $this->expense(100_000, ['kas_kecil_id' => $bank->id]);
        $third->update(['status' => 'Disetujui']);
        $this->setting(false);
        $third->fresh()->update(['amount' => 90_000]);
        $saldo(8_882_374);
    }

    /** Dibayar di depan: hanya kelebihan notanya yang memotong rekening, otomatis dan sekali saja. */
    public function test_kelebihan_nota_advance_yang_dibayar_di_depan_memotong_otomatis(): void
    {
        $bank  = $this->account('Bank Potong', PaymentAccount::TYPE_BANK, 'PT');
        $other = $this->account('Bank Lain', PaymentAccount::TYPE_BANK, 'PT');
        $saldo = fn (int $expected, ?PaymentAccount $account = null) => $this->assertEqualsWithDelta($expected, (float) ($account ?? $bank)->fresh()->current_balance, 0.01);

        // Kelebihan 200 ribu sudah ada sebelum setting dinyalakan.
        $this->setting(false);
        $advance = $this->advance(1_000_000);
        app(Payout::class)->advance($advance, 1_000_000, $bank, $this->finance);
        $this->batch($advance, 600_000);
        $second = $this->batch($advance, 600_000);
        $saldo(9_000_000);

        $this->setting(true, $bank->id);
        KasKecil::syncUpfront();
        KasKecil::syncUpfront();
        $saldo(8_800_000);
        $this->assertEquals(200_000, $this->cuts($advance)->sole()->amount);
        $this->assertSame([1_200_000.0, 'exact_match'], [(float) $advance->fresh()->paid, app(RealisasiService::class)->evaluateStatus($advance->fresh())['status']]);

        // Nota baru masuk tanpa persetujuan dan dipotong utuh; bila ternyata dari bank lain, pindah.
        $third = $this->batch($advance, 300_313);
        $saldo(8_499_687);
        $target = ['type' => 'nota', 'id' => $third->items()->sole()->id, 'amount' => 300_313];
        $this->assertSame([], app(MutationRecorder::class)->record($other, $this->finance, [['row' => $this->row(300_313, 'TRSF'), 'targets' => [$target]]], 'tes')['failed']);
        $saldo(8_800_000);
        $saldo(9_699_687, $other);

        // Setting dimatikan: potongan yang ada tidak ditarik. Nota dihapus: kelebihannya kembali.
        $this->setting(false);
        KasKecil::syncAdvance($advance->fresh());
        $saldo(8_800_000);
        app(RealisasiService::class)->deleteBatch($second->fresh());
        $saldo(9_000_000);

        // Masih dalam yang dibayar di depan: tidak memotong apa pun.
        $this->setting(true, $bank->id);
        $small = $this->advance(1_000_000, ['pay_parallel' => false, 'status' => Advance::STATUS_DIBAYARKAN, 'paid' => 1_000_000]);
        $this->batch($small, 400_000);
        $saldo(9_000_000);
        $this->assertSame('under_run', app(RealisasiService::class)->evaluateStatus($small->fresh())['status']);
    }

    private function row(int $amount, string $description): array
    {
        return ['key' => sha1(Str::random(20)), 'date' => today()->subDays(4)->toDateString(), 'direction' => 'out', 'amount' => (float) $amount, 'description' => $description, 'balance' => null];
    }

    private function record(PaymentAccount $bank, array $rows, array $results): array
    {
        return app(MutationRecorder::class)->record($bank, $this->finance, array_map(fn ($row, $result) => ['row' => $row, 'targets' => $result['candidates'][$result['pick']]['targets']], $rows, $results), 'tes');
    }

    private function setting(bool $on, ?int $account = null): void
    {
        $settings = app(GeneralSettings::class);
        $settings->advance_parallel_payment = false;
        $settings->kas_kecil_nota = $on;
        $settings->nota_account_id = $account;
        $settings->save();
    }

    private function assertBalance(int $expected): void
    {
        $box = $this->box->fresh();
        $this->assertEqualsWithDelta($expected, $box->getAvailableBalance(), 0.01);
        $this->assertEqualsWithDelta($expected, (float) $box->current_balance, 0.01, 'Saldo tersimpan ikut.');
    }

    private function cuts(Advance $advance): \Illuminate\Support\Collection
    {
        return Transaction::where('reference_type', Transaction::REFERENCE_NOTA)
            ->whereIn('reference_id', $advance->realizasis()->get()->flatMap->items->pluck('id'))->orderBy('id')->get();
    }

    private function batch(Advance $advance, int $price, array $item = []): Realisasi
    {
        return app(RealisasiService::class)->createBatch($advance->fresh(), ['uploaded_by' => $this->owner->id], [$item + ['name' => 'Belanja', 'quantity' => 1, 'price' => $price]]);
    }

    private function advance(int $amount, array $extra = []): Advance
    {
        return Advance::create($extra + [
            'user_id' => $this->owner->id, 'submission_date' => today(), 'category' => 'Project Support',
            'keterangan_advance' => 'Plafon ' . Str::random(4), 'amount' => $amount, 'status' => Advance::STATUS_DISETUJUI,
        ])->fresh();
    }

    private function expense(int $amount, array $extra = []): Expense
    {
        return Expense::create($extra + [
            'user_id' => $this->owner->id, 'submission_date' => today()->subDays(3), 'category' => 'Operational',
            'keterangan_expense' => 'Tinta printer', 'amount' => $amount, 'status' => 'Pending',
            'attachment' => 'expense/invoice/nota.jpg', 'kas_kecil_id' => $this->box->id,
        ])->fresh();
    }

    private function account(string $name, string $type, string $holder): PaymentAccount
    {
        return PaymentAccount::create(['name' => $name, 'type' => $type, 'account_holder' => $holder, 'initial_balance' => 10_000_000, 'is_active' => true]);
    }

    private function user(string $role): User
    {
        $user = User::forceCreate([
            'username' => 'kk_' . Str::lower(Str::random(8)), 'firstname' => 'Tesnota', 'lastname' => $role,
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'), 'is_active' => true, 'push_enabled' => false,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
