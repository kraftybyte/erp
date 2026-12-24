<?php

namespace App\Filament\Resources\PaymentAccountResource\Pages;

use App\Filament\Resources\PaymentAccountResource;
use App\Models\Transaction;
use App\Services\KasKecil;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewPaymentAccount extends ViewRecord
{
    protected static string $resource = PaymentAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make(),
            // Petty cash yang dicatat dari mutasi sebelum Kas Kecil ini dibuat: dipilih sendiri, transaksi bank-nya tetap.
            Actions\Action::make('claimPettyCash')
                ->label('Ambil petty cash lama')
                ->icon('heroicon-o-arrow-down-tray')
                ->authorize('update')
                ->visible(fn () => $this->record->isKasKecil() && KasKecil::unclaimed()->exists())
                ->modalHeading('Masukkan petty cash lama ke ' . $this->record->name)
                ->modalDescription('Transfer petty cash yang dulu dicatat sebagai uang keluar. Yang dicentang dicatat masuk ke Kas Kecil ini dan tidak lagi dihitung pengeluaran; transaksi di rekening bank tidak berubah.')
                ->form([
                    Forms\Components\CheckboxList::make('ids')
                        ->label('Petty cash')
                        ->options(fn () => KasKecil::unclaimed()->with('paymentAccount')->orderBy('transaction_date')->get()
                            ->mapWithKeys(fn (Transaction $out) => [$out->id => $out->transaction_date?->format('d/m/Y') . ' · Rp ' . number_format((float) $out->amount, 0, ',', '.')
                                . ' · ' . ($out->paymentAccount?->name ?? '-') . ' · ' . \Illuminate\Support\Str::limit((string) $out->description, 60)]))
                        ->default(fn () => KasKecil::unclaimed()->pluck('id')->all())
                        ->bulkToggleable()
                        ->required(),
                ])
                ->action(function (array $data) {
                    $count = KasKecil::claim($this->record, array_map('intval', $data['ids']), auth()->user());

                    Notification::make()->title("{$count} petty cash masuk ke {$this->record->name}")->success()->send();
                    $this->record->refresh();
                }),
        ];
    }
}
