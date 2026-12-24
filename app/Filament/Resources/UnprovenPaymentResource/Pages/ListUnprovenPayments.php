<?php

namespace App\Filament\Resources\UnprovenPaymentResource\Pages;

use App\Filament\Resources\BankMutationResource;
use App\Filament\Resources\BankMutationResource\Pages\UploadMutations;
use App\Filament\Resources\UnprovenPaymentResource;
use App\Models\UnprovenPayment;
use App\Services\BankStatement\MutationMatcher;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListUnprovenPayments extends ListRecords
{
    protected static string $resource = UnprovenPaymentResource::class;

    public function getSubheading(): ?string
    {
        return 'Uang keluar di mutasi rekening yang belum ada nota, expense, atau advance-nya. Punya struknya: Unggah struk. Notanya sudah ada di ERP: Cocokkan. Baris hilang dari daftar setelah dicatat.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('rematch')
                ->label('Cocokkan ulang semua')
                ->icon('heroicon-o-arrow-path')
                ->visible(fn () => (bool) auth()->user()?->can('update_unproven::payment'))
                ->action(fn () => $this->rematch()),
            Actions\Action::make('upload')
                ->label('Unggah mutasi')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->url(BankMutationResource::getUrl('upload'))
                ->visible(fn () => UploadMutations::canAccess()),
        ];
    }

    /**
     * Petunjuk tiap baris diperbarui: yang sekarang ada pasangannya diberi
     * tahu, dicatatnya tetap lewat Cocokkan.
     */
    private function rematch(): void
    {
        $found = 0;

        foreach (UnprovenPayment::unresolved()->with('paymentAccount')->get()->groupBy('payment_account_id') as $payments) {
            $payments = $payments->values();
            $results  = app(MutationMatcher::class)->match($payments->map->row()->all(), $payments[0]->paymentAccount);

            foreach ($payments as $index => $payment) {
                $result    = $results[$index];
                $candidate = $result['candidates'][$result['pick'] ?? 0] ?? null;
                $found    += $candidate ? 1 : 0;

                $payment->update(['note' => $candidate ? 'Ada pasangan: ' . $candidate['label'] . '. Klik Cocokkan untuk mencatat.' : $result['note']]);
            }
        }

        Notification::make()->title($found ? "{$found} pembayaran sekarang ada pasangannya" : 'Belum ada pasangan baru')->success()->send();
    }
}
