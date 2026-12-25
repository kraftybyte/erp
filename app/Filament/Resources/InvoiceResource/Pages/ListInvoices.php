<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Concerns\ExportsTableToExcel;
use App\Services\ReportPdfBuilder;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Database\Eloquent\Builder;
use TomatoPHP\FilamentInvoices\Filament\Resources\InvoiceResource\Pages\ListInvoices as BaseListInvoices;
use TomatoPHP\FilamentInvoices\Facades\FilamentInvoices;
use Filament\Resources\Pages\ListRecords\Tab;

class ListInvoices extends BaseListInvoices
{
    use ExportsTableToExcel;

    protected static string $resource = \App\Filament\Resources\InvoiceResource::class;

    public function mount(): void
    {
        parent::mount();
        FilamentInvoices::loadTypes();
    }

    protected function getHeaderActions(): array
    {
        // Pengaturan status invoice tidak untuk user sales (deal tertentu saja).
        return collect(parent::getHeaderActions())
            ->each(fn ($action) => $action->getName() === 'setting' ? $action->hidden(fn () => auth()->user()?->limitedDealIds() !== null) : null)
            ->prepend(ActionGroup::make([
                Action::make('exportUnpaidPdf')
                    ->label('Tagihan belum dibayar')
                    ->icon('heroicon-o-clock')
                    ->action(fn () => $this->downloadPdf('Tagihan Belum Dibayar', app(ReportPdfBuilder::class)->unpaidInvoices(static::getResource()::getEloquentQuery()))),
                $this->pdfExportAction('Invoice', fn (Builder $query, array $filters) => app(ReportPdfBuilder::class)->invoices($query->get(), $filters))
                    ->label('Invoice di tabel ini'),
            ])->label('Export PDF')->icon('heroicon-o-document-text')->color('gray')->button())
            ->all();
    }

    protected function getHeaderWidgets(): array
    {
        return [
            \App\Filament\Resources\InvoiceResource\Widgets\InvoiceStatsWidget::class,
        ];
    }

    public function getTabs(): array
    {
        $tabs = [
            null => Tab::make('All'),
            'Proforma Invoice' => Tab::make()->query(fn ($query) => $query->where('type', '=', 'estimate')),
            'Invoice' => Tab::make()->query(fn ($query) => $query->where('type', '=', 'sale')),
        ];

        return $tabs;
    }
}