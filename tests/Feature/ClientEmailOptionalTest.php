<?php

namespace Tests\Feature;

use App\Filament\Resources\ContractResource\Pages\CreateContract;
use App\Filament\Resources\DealResource\Pages\CreateDeal;
use App\Filament\Resources\DealResource\Pages\EditDeal;
use App\Filament\Resources\DealResource\Pages\ListDeals;
use App\Filament\Resources\LeadsResource\Pages\CreateLeads;
use App\Filament\Resources\LeadsResource\Pages\EditLeads;
use App\Filament\Resources\LeadsResource\Pages\ListLeads;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Models\Deal;
use App\Models\Leads;
use App\Models\Quotation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Email leads dan deal tidak wajib: kosong menjadi "-", dan "-" tidak pernah menahan form berikutnya. */
class ClientEmailOptionalTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::forceCreate([
            'username' => 'ce_' . Str::lower(Str::random(8)), 'firstname' => 'Tes', 'lastname' => 'Email',
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'), 'is_active' => true, 'push_enabled' => false,
        ]);
        $user->assignRole('super_admin');
        $this->actingAs($user);
    }

    public function test_leads_tanpa_email_sampai_deal(): void
    {
        $name = 'PT Tanpa Email ' . Str::random(5);
        $form = ['nama_pic' => 'Pic', 'nama_perusahaan' => $name, 'telephone' => '0812', 'source' => 'Website', 'status' => 'Dalam Komunikasi'];

        // Bawaan "-", dan dikosongkan pun tersimpan "-".
        Livewire::test(CreateLeads::class)->assertFormSet(['email' => '-'])->fillForm($form + ['email' => null])->call('create')->assertHasNoFormErrors();
        $lead = Leads::where('nama_perusahaan', $name)->sole();
        $this->assertSame('-', $lead->email);

        Livewire::test(EditLeads::class, ['record' => $lead->id])->call('save')->assertHasNoFormErrors();
        Livewire::test(EditLeads::class, ['record' => $lead->id])->fillForm(['email' => 'bukan email'])->call('save')->assertHasFormErrors(['email']);

        Livewire::test(ListLeads::class)->callTableAction('Convert', $lead, ['alamat' => null, 'NPWP' => null, 'status' => 'Negosiasi'])->assertHasNoTableActionErrors();
        $deal = Deal::where('lead_id', $lead->id)->sole();
        $this->assertSame(['-', '-'], [$deal->email, $deal->alamat]);
        Livewire::test(EditDeal::class, ['record' => $deal->id])->call('save')->assertHasNoFormErrors();

        // Dokumen dari deal itu tidak memuat "-" sebagai email dan tidak tertahan.
        Livewire::test(CreateContract::class)->fillForm(['deal_id' => $deal->id, 'client_email' => '-'])->call('create')->assertHasNoFormErrors(['client_email']);
        Livewire::withQueryParams(['deal' => $deal->id])->test(CreateQuotation::class)
            ->assertFormSet(['nama_perusahaan' => $name, 'email' => null])
            ->tap(function ($page) {
                $key = array_key_first($page->get('data.items'));
                $page->set("data.items.{$key}.is_manual", true)->set("data.items.{$key}.manual_text", 'Jasa')
                    ->set("data.items.{$key}.qty", '1')->set("data.items.{$key}.vat_percentage", '0')->set("data.items.{$key}.price", '1000000');
            })
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame($deal->id, (int) Quotation::where('nama_perusahaan', $name)->sole()->deal_id);
    }

    public function test_deal_baru_dan_import_excel_tanpa_email(): void
    {
        $name = 'PT Deal ' . Str::random(5);
        Livewire::test(CreateDeal::class)->fillForm(['company_id' => \App\Models\Company::create(['name' => $name])->id, 'telephone' => '0812', 'source' => 'Website', 'status' => 'Negosiasi'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame('-', Deal::where('nama_perusahaan', $name)->sole()->email);

        $csv = "nama_pic,nama_perusahaan,email,telephone,NPWP,status,product_id\nPic,{$name} A,,0812,NP-1,Negosiasi,\nPic,{$name} B,-,0812,,Negosiasi,99999999\n";
        Livewire::test(ListDeals::class)->callAction('import_excel', ['file' => [UploadedFile::fake()->createWithContent('deal.csv', $csv)]])->assertHasNoActionErrors();
        $this->assertSame(['-', '-'], Deal::where('nama_perusahaan', 'like', "{$name} %")->pluck('email')->all());
        $this->assertSame('NP-1', Deal::where('nama_perusahaan', "{$name} A")->sole()->NPWP);
    }

    public function test_total_harga_produk_mengikuti_harga_dan_pajak(): void
    {
        $page = Livewire::test(CreateProduct::class)->set('data.pajak', ['12'])->set('data.harga_layanan', '100000');
        $this->assertEquals(112_000, $page->get('data.total_harga'));
        $this->assertEquals(0, $page->set('data.harga_layanan', '')->get('data.total_harga'));
    }
}
