<?php

namespace App\Filament\Resources\DealResource\RelationManagers;

use App\Filament\Resources\QuotationResource;
use App\Helpers\ColorHelper;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use App\Models\Quotation;

class QuotationsRelationManager extends RelationManager
{
    protected static string $relationship = 'quotations';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('nama_perusahaan')
            ->columns([
                Tables\Columns\TextColumn::make('id') ->label('ID'),
                Tables\Columns\TextColumn::make('nama_perusahaan')->label('Nama Perusahaan')
                    ->url(fn ($record) => url("/quotations/{$record->id}/download")),
                    Tables\Columns\TextColumn::make('status')
                        ->badge()
                        ->color(fn ($record) => ColorHelper::quotationStatus($record->status)),
                    Tables\Columns\TextColumn::make('grand_total')
                        ->label('Total Quotation')
                        ->rupiah(),
            ])
            ->filters([])
            // Buat dan edit memakai form menu Quotation (nomor dan item ikut tersimpan), tertaut ke Deal ini.
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->url(fn () => QuotationResource::getUrl('create', ['deal' => $this->getOwnerRecord()->getKey()])),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->url(fn (Quotation $record) => QuotationResource::getUrl('edit', ['record' => $record])),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }
}
