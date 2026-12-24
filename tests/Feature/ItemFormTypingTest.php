<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Filament\Resources\QuotationResource\Pages\CreateQuotation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Kolom angka item dikirim ke server saat pindah kolom, bukan per ketikan
 * (form berisi banyak item terasa lambat), dan totalnya tetap dihitung.
 */
class ItemFormTypingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_angka_item_dihitung_saat_pindah_kolom(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::forceCreate([
            'username' => 'it_' . Str::lower(Str::random(8)), 'firstname' => 'Tes', 'lastname' => 'Item',
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'), 'is_active' => true, 'push_enabled' => false,
        ]);
        $user->assignRole('super_admin');
        $this->actingAs($user);

        foreach ([CreateQuotation::class => 'items', CreateInvoice::class => 'invoicesItems'] as $form => $items) {
            $page = Livewire::test($form);
            $key  = array_key_first($page->get("data.{$items}"));

            foreach (['qty', 'price', 'discount', 'vat_percentage'] as $field) {
                $page->assertSeeHtml("wire:model.blur=\"data.{$items}.{$key}.{$field}\"")
                    ->assertDontSeeHtml("wire:model.live=\"data.{$items}.{$key}.{$field}\"");
            }

            $page->set("data.{$items}.{$key}.qty", '3')->set("data.{$items}.{$key}.price", '100000')
                ->set("data.{$items}.{$key}.discount", '50000')->set("data.{$items}.{$key}.vat_percentage", '10');
            $this->assertEquals(275_000, $page->get("data.{$items}.{$key}.total"), $form);
        }

        $this->assertEquals(275_000, Livewire::test(CreateQuotation::class)
            ->set('data.items', ['a' => ['qty' => 1, 'price' => 0, 'discount' => 0, 'vat_percentage' => 10]])
            ->set('data.items.a.price', '250000')->get('data.grand_total'));
    }
}
