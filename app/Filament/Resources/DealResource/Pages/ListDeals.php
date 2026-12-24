<?php

namespace App\Filament\Resources\DealResource\Pages;

use App\Filament\Resources\DealResource;
use App\Imports\DealImport;
use App\Exports\SampleExport;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Validators\ValidationException;


class ListDeals extends ListRecords
{
    protected static string $resource = DealResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
            Actions\Action::make('download_sample')
                ->label('Download Sample')
                ->color('gray')
                ->icon('heroicon-m-arrow-down-tray')
                ->action(function () {
                    return Excel::download(new SampleExport(), 'sample_deals.xlsx');
                }),
            Actions\Action::make('import_excel')
                ->authorize(fn () => auth()->user()?->can('create_deal'))
                ->label('Import Excel')
                ->color('info')
                ->icon('heroicon-m-clipboard')
                ->form([
                    \Filament\Forms\Components\FileUpload::make('file')
                        ->label('File Excel')
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'application/vnd.ms-excel',
                            'text/csv',
                            'text/plain',
                        ])
                        // Berisi data klien: dibaca langsung, tidak disimpan di folder publik.
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data) {
                    try {
                        Excel::import(new DealImport(), $data['file']);
                    } catch (ValidationException $e) {
                        \Filament\Notifications\Notification::make()
                            ->title('Import dibatalkan, tidak ada data yang masuk')
                            ->body(collect($e->failures())->take(5)->map(fn ($failure) => "Baris {$failure->row()}: " . implode(' ', $failure->errors()))->implode('<br>'))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    \Filament\Notifications\Notification::make()
                        ->title('Import Berhasil')
                        ->body('Data deal berhasil diimpor.')
                        ->success()
                        ->send();
                })
                ->modalHeading('Import Data Deal')
                ->modalSubmitActionLabel('Import'),
        ];
    }
}