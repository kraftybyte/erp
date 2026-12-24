<?php

namespace App\Filament\Actions;

use App\Exceptions\PaymentDateException;
use App\Models\Advance;
use App\Models\Expense;
use App\Models\Invoice;
use App\Services\PaymentDate;
use Filament\Actions\Action as PageAction;
use Filament\Actions\MountableAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action as TableAction;
use Illuminate\Support\Carbon;

/**
 * "Ubah tanggal bayar" di invoice, expense, dan advance: tanggal pembayaran
 * yang sudah tercatat dikoreksi ke tanggal di bukti bayar, tanpa dibatalkan
 * dan dicatat ulang. Siapa yang boleh dan kapan tombolnya muncul diatur
 * resource-nya (->authorize / ->visible).
 */
class ChangePaymentDateAction
{
    public static function table(): TableAction
    {
        return self::configure(TableAction::make('changePaymentDate'));
    }

    public static function page(): PageAction
    {
        return self::configure(PageAction::make('changePaymentDate'));
    }

    private static function configure(MountableAction $action): MountableAction
    {
        return $action
            ->label('Ubah tanggal bayar')
            ->icon('heroicon-m-calendar-days')
            ->color('gray')
            ->modalHeading('Ubah tanggal bayar')
            ->modalSubmitActionLabel('Simpan')
            ->form(function (Invoice|Expense|Advance $record) {
                $options = PaymentDate::options($record);
                $only    = count($options) === 1 ? array_key_first($options) : null;

                return [
                    Forms\Components\Select::make('payment')
                        ->label('Pembayaran')
                        ->options($options)
                        ->default($only)
                        ->helperText($options === [] ? 'Pembayaran dari mutasi rekening mengikuti tanggal bank; nota dari Kas Kecil mengikuti tanggal struknya.' : null)
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn ($state, Forms\Set $set) => $set('date', PaymentDate::payments($record)->whereKey($state)->first()?->transaction_date?->toDateString())),
                    Forms\Components\DatePicker::make('date')
                        ->label('Tanggal bayar')
                        ->default($only ? PaymentDate::payments($record)->whereKey($only)->first()?->transaction_date?->toDateString() : null)
                        ->maxDate(now())
                        ->required(),
                ];
            })
            ->action(function (Invoice|Expense|Advance $record, array $data) {
                try {
                    app(PaymentDate::class)->change($record, (int) $data['payment'], Carbon::parse($data['date']), auth()->user());
                } catch (PaymentDateException $e) {
                    Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Tanggal bayar disimpan')->success()->send();
            });
    }
}
