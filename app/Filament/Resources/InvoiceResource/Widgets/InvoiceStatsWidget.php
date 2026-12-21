<?php

namespace App\Filament\Resources\InvoiceResource\Widgets;

use App\Helpers\Money;
use App\Models\Invoice;
use App\Services\FinanceOverview;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use TomatoPHP\FilamentInvoices\Models\InvoiceMeta;

/**
 * Ringkasan invoice dalam Rupiah. "Sudah dibayar" = uang yang benar-benar
 * diterima (kolom paid), bukan harga penuh invoice DP yang sudah lunas DP-nya;
 * "Belum dibayar" = sisa tagihan menurut Invoice::amountDue() (DP: uang
 * mukanya, pelunasan: harga penuh dikurangi DP), tanpa proforma.
 */
class InvoiceStatsWidget extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        // User sales: angka dari deal yang dipilih untuknya saja, sama dengan tabelnya.
        $base  = fn () => auth()->user()?->limitToDeals(Invoice::query()) ?? Invoice::query();
        $sales = $base()
            ->where('type', 'sale')
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', FinanceOverview::INVOICE_CANCELLED));

        $due = (clone $sales)
            ->with('parentInvoice')
            ->get()
            ->sum(fn (Invoice $invoice) => FinanceOverview::invoiceUnpaid($invoice));

        // Potongan pajak klien (PPh 23, PPN WAPU) menambah kolom paid tanpa uang masuk.
        $withheld = (float) DB::table((new InvoiceMeta)->getTable())
            ->where('key', 'withholding')
            ->whereIn('invoice_id', (clone $sales)->select('id'))
            ->sum('value');

        return [
            Stat::make('Jumlah invoice', number_format($base()->whereNull('deleted_at')->count(), 0, ',', '.'))
                ->icon('heroicon-o-document-text'),
            Stat::make('Sudah dibayar', Money::rupiah((float) (clone $sales)->sum('paid') - $withheld))
                ->description('Uang yang sudah diterima dari invoice penjualan')
                ->icon('heroicon-o-check-circle'),
            Stat::make('Belum dibayar', Money::rupiah($due))
                ->description('Sisa tagihan invoice penjualan yang belum lunas, termasuk draft')
                ->icon('heroicon-o-clock'),
        ];
    }
}
