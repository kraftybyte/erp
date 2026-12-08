<?php

namespace App\Filament\Resources\BankMutationResource\Pages;

use App\Filament\Resources\BankMutationResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListBankMutations extends ListRecords
{
    protected static string $resource = BankMutationResource::class;

    public function getSubheading(): ?string
    {
        return 'Mutasi yang dicatat dari halaman ini atau lewat /mutasi di bot keuangan.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('upload')
                ->label('Unggah mutasi')
                ->icon('heroicon-o-arrow-up-tray')
                ->url(BankMutationResource::getUrl('upload'))
                ->visible(fn () => UploadMutations::canAccess()),
        ];
    }
}
