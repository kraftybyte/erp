<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FinanceOverview;
use App\Services\InvoicePayment;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Invoice pelunasan menagih harga penuh dikurangi DP, sama dengan "Sisa
 * Pembayaran" di PDF. Contoh: pekerjaan Rp 10 jt, DP 30% (Rp 3 jt).
 */
class PelunasanTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->user = $this->user('super_admin');
        $this->actingAs($this->user);
    }

    public function test_pelunasan_yang_dibayar_sesuai_pdf_jadi_lunas(): void
    {
        $dp    = $this->invoice(['type_payment' => 'dp_30', 'paid' => 3_000_000, 'status' => 'paid']);
        $final = $this->invoice(['type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id]);

        $this->assertEquals(7_000_000, $final->amountDue());
        $this->assertEquals(7_000_000, InvoicePayment::remaining($final));
        $this->assertEquals(7_000_000, FinanceOverview::invoiceUnpaid($final));

        $account = PaymentAccount::create([
            'name' => 'Rekening Tes ' . Str::upper(Str::random(4)), 'bank_name' => 'BCA',
            'account_number' => '123', 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true,
        ]);
        $paid = app(InvoicePayment::class)->pay($final, 7_000_000, $account, $this->user);

        // Dulu tetap "partial" dengan piutang Rp 3 jt (sebesar DP).
        $this->assertSame('paid', $paid->status);
        $this->assertEquals(0, FinanceOverview::invoiceUnpaid($paid));
    }

    public function test_dp_bersen_ditagih_bulat_dan_pembayaran_tercatat_sekali(): void
    {
        // 1.370.850 × 25% = 342.712,50; PDF menulis Rp342.713, klien mentransfer itu.
        $dp = $this->invoice(['type_payment' => 'dp_25', 'subtotal' => 1_235_000, 'total' => 1_370_850, 'grand_total' => 1_370_850]);
        $this->assertEquals(342_713, $dp->amountDue());

        $account = PaymentAccount::create([
            'name' => 'Rekening Tes ' . Str::upper(Str::random(4)), 'bank_name' => 'BCA',
            'account_number' => '123', 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true,
        ]);
        // Kolom lama yang masih terisi di data lama: dulu observer mencatat transaksi kedua.
        $dp->forceFill(['payment_account_id' => $account->id])->save();

        $paid = app(InvoicePayment::class)->pay($dp, 342_713, $account, $this->user);

        $this->assertSame('paid', $paid->status);
        $this->assertSame(1, Transaction::where('reference_type', 'invoice')->where('reference_id', $dp->id)->count());
        $this->assertEquals(342_713, (float) $account->fresh()->current_balance);

        $final = $this->invoice(['type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id, 'grand_total' => 1_370_850]);
        $this->assertEquals(1_028_137, $final->amountDue(), 'Pelunasan = harga penuh − DP yang ditagih, tanpa sen.');
    }

    public function test_pelunasan_lama_tanpa_tautan_memakai_catatan_dp(): void
    {
        $final = $this->invoice(['type_payment' => 'final_payment', 'notes' => "DP: 30% - Rp 3.000.000\n"]);

        $this->assertEquals(7_000_000, $final->amountDue());
    }

    public function test_pelunasan_tanpa_informasi_dp_tetap_ditagih_penuh(): void
    {
        $final = $this->invoice(['type_payment' => 'final_payment']);

        $this->assertNull($final->settledDp());
        $this->assertEquals(10_000_000, $final->amountDue());
    }

    public function test_tombol_buat_pelunasan_membuat_invoice_yang_tertaut(): void
    {
        $dp = $this->invoice(['type_payment' => 'dp_30', 'paid' => 3_000_000, 'status' => 'paid']);
        $dp->invoicesItems()->create(['item' => 'Booth 3x3', 'qty' => 1, 'price' => 10_000_000, 'original_price' => 10_000_000, 'discount' => 0, 'vat' => 0, 'total' => 10_000_000]);

        Livewire::test(ListInvoices::class)
            ->assertTableActionVisible('pelunasan', $dp)
            ->callTableAction('pelunasan', $dp);

        $final = Invoice::where('parent_invoice_id', $dp->id)->sole();
        $this->assertSame(['final_payment', 'draft'], [$final->type_payment, $final->status]);
        $this->assertSame($dp->nama_perusahaan, $final->nama_perusahaan);
        $this->assertSame(['Booth 3x3'], $final->invoicesItems->pluck('item')->all());
        $this->assertEquals(7_000_000, $final->amountDue());
        $this->assertNotSame($dp->uuid, $final->uuid);

        // Sudah ada pelunasannya: tombolnya tidak muncul lagi.
        Livewire::test(ListInvoices::class)->assertTableActionHidden('pelunasan', $dp->fresh());
    }

    public function test_tombol_pelunasan_hanya_untuk_invoice_dp(): void
    {
        $full = $this->invoice(['type_payment' => 'full_payment']);

        Livewire::test(ListInvoices::class)->assertTableActionHidden('pelunasan', $full);
    }

    public function test_daftar_invoice_menampilkan_yang_ditagih_dp_dan_pelunasan(): void
    {
        $dp    = $this->invoice(['type_payment' => 'dp_30', 'paid' => 3_000_000, 'status' => 'paid']);
        $final = $this->invoice(['type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id]);

        // Kolom Total = harga penuh Rp 10 jt; yang ditagih tertulis di bawahnya dan di jenis pembayaran.
        Livewire::test(ListInvoices::class)
            ->searchTable($final->uuid)
            ->assertCanSeeTableRecords([$final])
            ->assertSee('Pelunasan • Rp 7.000.000')
            ->assertSee('Ditagih Rp 7.000.000');

        Livewire::test(ListInvoices::class)
            ->searchTable($dp->uuid)
            ->assertCanSeeTableRecords([$dp])
            ->assertSee('DP 30% • Rp 3.000.000')
            ->assertSee('Ditagih Rp 3.000.000');
    }

    public function test_invoice_dp_dipilih_di_form_pelunasan(): void
    {
        $dp    = $this->invoice(['type_payment' => 'dp_30']);
        $other = $this->invoice(['type_payment' => 'dp_50', 'nama_perusahaan' => 'PT Klien Lain ' . Str::random(4)]);
        $final = $this->invoice(['type_payment' => 'final_payment']);
        $final->invoicesItems()->create(['item' => 'Booth 3x3', 'qty' => 1, 'price' => 10_000_000, 'original_price' => 10_000_000, 'discount' => 0, 'vat' => 0, 'total' => 10_000_000]);

        $options = \App\Filament\Resources\InvoiceResource::dpInvoiceOptions(null, $final->nama_perusahaan, $final->id);
        $this->assertArrayHasKey($dp->id, $options, 'Invoice DP client yang sama ditawarkan.');
        $this->assertArrayNotHasKey($other->id, $options, 'Invoice DP client lain tidak.');
        $this->assertStringContainsString('DP 30% · Rp 3.000.000 dari Rp 10.000.000', $options[$dp->id]);

        Livewire::test(EditInvoice::class, ['record' => $final->getRouteKey()])
            ->assertFormFieldIsVisible('parent_invoice_id')
            ->fillForm(['parent_invoice_id' => $dp->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($dp->id, $final->fresh()->parent_invoice_id);
        $this->assertEquals(7_000_000, $final->fresh()->amountDue());

        // Diganti jadi full payment: tautannya dilepas.
        Livewire::test(EditInvoice::class, ['record' => $final->getRouteKey()])
            ->fillForm(['type_payment' => 'full_payment'])
            ->assertFormFieldIsHidden('parent_invoice_id')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($final->fresh()->parent_invoice_id);
    }

    public function test_pdf_pelunasan_dihitung_dari_item_pelunasan_sendiri(): void
    {
        // Pekerjaan Rp 66,5 jt, DP 50% sudah dibayar Rp 33,25 jt.
        $dp = $this->invoice(['type_payment' => 'dp_50', 'subtotal' => 66_500_000, 'total' => 66_500_000, 'grand_total' => 66_500_000, 'paid' => 33_250_000, 'status' => 'paid']);

        // Di pelunasan diberi diskon dan dua item dinolkan: Grand Total Rp 58,875 jt.
        $final = $this->invoice([
            'type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id, 'notes' => 'Dua item LOVE tidak jadi dipasang.',
            'subtotal' => 63_300_000, 'total_discount' => 4_425_000, 'total' => 58_875_000, 'grand_total' => 58_875_000,
        ]);
        foreach ([['Booth', 63_300_000, 4_425_000], ['LOVE kiri', 0, 0], ['LOVE kanan', 0, 0]] as [$item, $price, $discount]) {
            $final->invoicesItems()->create(['item' => $item, 'qty' => 1, 'price' => $price, 'original_price' => $price, 'discount' => $discount, 'vat_percentage' => 0, 'vat' => 0, 'total' => $price - $discount]);
        }

        // Dulu Total Tagihan diambil dari invoice DP (Rp 66,5 jt), sisanya Rp 33,25 jt.
        $this->assertEquals(25_625_000, $final->amountDue());

        $pdf = $this->pdfText($final);
        $this->assertStringContainsString('Total Tagihan : Rp58.875.000', $pdf);
        $this->assertStringContainsString('DP (Sudah Bayar) : (-) Rp33.250.000', $pdf);
        $this->assertStringContainsString('Sisa Pembayaran : Rp25.625.000', $pdf);
        $this->assertStringContainsString('Catatan: Dua item LOVE tidak jadi dipasang.', $pdf);
    }

    public function test_dp_yang_dipotong_adalah_yang_dibayar_di_invoice_dp(): void
    {
        // Ditandai lunas walau klien hanya membayar Rp 2,5 jt dari DP Rp 3 jt.
        $dp    = $this->invoice(['type_payment' => 'dp_30', 'paid' => 2_500_000, 'status' => 'paid']);
        $final = $this->invoice(['type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id]);

        $this->assertEquals(7_500_000, $final->amountDue());

        // DP belum lunas: DP yang ditagihnya yang dipotong, supaya tidak ditagih dua kali.
        $dp->update(['status' => 'partial']);
        $this->assertEquals(7_000_000, $final->fresh()->amountDue());
    }

    public function test_form_pelunasan_menampilkan_tagihan_sebelum_disimpan(): void
    {
        $dp    = $this->invoice(['type_payment' => 'dp_30', 'paid' => 3_000_000, 'status' => 'paid']);
        $final = $this->invoice(['type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id]);
        $final->invoicesItems()->create(['item' => 'Booth 3x3', 'qty' => 1, 'price' => 10_000_000, 'original_price' => 10_000_000, 'discount' => 0, 'vat_percentage' => 0, 'vat' => 0, 'total' => 10_000_000]);

        $form = Livewire::test(EditInvoice::class, ['record' => $final->getRouteKey()])
            ->assertSee('Total Tagihan Rp 10.000.000 · DP (sudah bayar) (−) Rp 3.000.000 · Sisa Rp 7.000.000');

        $key = array_key_first($form->get('data.invoicesItems'));
        $form->set("data.invoicesItems.{$key}.price", 8_000_000)
            ->assertSee('Total Tagihan Rp 8.000.000 · DP (sudah bayar) (−) Rp 3.000.000 · Sisa Rp 5.000.000')
            ->set('data.parent_invoice_id', null)
            ->assertSee('Total Tagihan Rp 8.000.000 · DP belum ada (pilih invoice DP-nya) · Sisa Rp 8.000.000');
    }

    public function test_baris_potongan_negatif_mengurangi_total(): void
    {
        $invoice = $this->invoice([]);
        $invoice->invoicesItems()->create(['item' => 'Booth 3x3', 'qty' => 1, 'price' => 10_000_000, 'original_price' => 10_000_000, 'discount' => 0, 'vat_percentage' => 0, 'vat' => 0, 'total' => 10_000_000]);
        $invoice->invoicesItems()->create(['item' => 'Potongan', 'qty' => 1, 'price' => 0, 'original_price' => 0, 'discount' => 0, 'vat_percentage' => 0, 'vat' => 0, 'total' => 0]);

        $form = Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()]);
        $key  = collect($form->get('data.invoicesItems'))->search(fn ($item) => $item['item'] === 'Potongan');

        // Dulu baris negatif dihitung Rp 0.
        $form->set("data.invoicesItems.{$key}.price", -1_000_000)
            ->assertSet("data.invoicesItems.{$key}.total", -1_000_000)
            ->assertSet('data.grand_total', 9_000_000)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(9_000_000, (float) $invoice->fresh()->grand_total);
        $this->assertStringContainsString('Grand Total : Rp9.000.000', $this->pdfText($invoice->fresh()));
    }

    // =================================================================

    private function pdfText(Invoice $invoice): string
    {
        $html = view('pdf.invoice-dynamic', ['invoice' => $invoice, 'themeColor' => '#f04f29', 'settings' => []])->render();

        return preg_replace('/[\s\x{00A0}\x{2003}]+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function invoice(array $attributes): Invoice
    {
        return Invoice::create($attributes + [
            'uuid'            => '#TES/' . Str::upper(Str::random(8)),
            'user_id'         => $this->user->id,
            'type'            => 'sale',
            'type_payment'    => 'full_payment',
            'status'          => 'draft',
            'nama_perusahaan' => 'PT Pelunasan Tes',
            'nama_pic'        => 'Budi',
            'date'            => today(),
            'due_date'        => today()->addDays(14),
            'subtotal'        => 10_000_000,
            'total'           => 10_000_000,
            'grand_total'     => 10_000_000,
            'paid'            => 0,
            'currency_id'     => 66,
        ]);
    }

    private function user(string $role): User
    {
        $user = User::forceCreate([
            'username'          => 'lunas_' . Str::lower(Str::random(8)),
            'firstname'         => 'Tes',
            'lastname'          => $role,
            'email'             => Str::lower(Str::random(10)) . '@example.test',
            'password'          => bcrypt('rahasia'),
            'email_verified_at' => now(),
            'is_active'         => true,
            'push_enabled'      => false,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
