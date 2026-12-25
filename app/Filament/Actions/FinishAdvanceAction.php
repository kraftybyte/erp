<?php

namespace App\Filament\Actions;

use App\Models\Advance;
use App\Services\RealisasiService;
use Filament\Actions\Action as PageAction;
use Filament\Actions\MountableAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action as TableAction;

/**
 * "Selesaikan Advance" di daftar, detail, dan halaman Realisasi: menutup
 * advance kapan saja, juga saat plafonnya belum terpakai penuh. Izinnya
 * restore_advance, sama dengan tindakan Finance lain di advance.
 */
class FinishAdvanceAction
{
    public static function table(): TableAction
    {
        // Penolakan ditampilkan saat ditekan, supaya daftar tidak menghitung realisasi tiap baris dua kali.
        return self::configure(TableAction::make('selesai'))
            ->visible(fn (Advance $record) => self::allowed($record));
    }

    public static function page(Advance $record): PageAction
    {
        return self::configure(PageAction::make('finish')->record($record))
            ->visible(fn () => self::allowed($record) && app(RealisasiService::class)->closeRefusal($record) === null);
    }

    private static function allowed(Advance $record): bool
    {
        return app(RealisasiService::class)->canUserFinish()
            && ! in_array($record->status, [Advance::STATUS_PENDING, Advance::STATUS_DITOLAK, Advance::STATUS_SELESAI], true);
    }

    private static function configure(MountableAction $action): MountableAction
    {
        return $action
            ->label('Selesaikan Advance')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Selesaikan advance ini?')
            ->modalDescription(fn (Advance $record) => app(RealisasiService::class)->closeSummary($record))
            ->modalSubmitActionLabel('Selesaikan')
            ->form([
                Forms\Components\Textarea::make('note')
                    ->label('Catatan')
                    ->placeholder('Opsional, misalnya: project batal, sisa dipakai tanpa nota')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->action(function (Advance $record, array $data, MountableAction $action) {
                try {
                    app(RealisasiService::class)->finishAdvance($record, true, $data['note'] ?? null);
                } catch (\InvalidArgumentException $e) {
                    Notification::make()->title('Advance belum bisa diselesaikan')->body($e->getMessage())->warning()->send();
                    $action->halt();
                }

                Notification::make()->title('Advance diselesaikan')->body('Status berubah menjadi Selesai.')->success()->send();
            });
    }
}
