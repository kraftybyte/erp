<?php

namespace App\Filament\Resources;

use BezhanSalleh\FilamentShield\Contracts\HasShieldPermissions;
use BezhanSalleh\FilamentShield\Support\Utils;
use App\Filament\Resources\PurchaseRequestResource\Pages;
use App\Helpers\ColorHelper;
use App\Models\PurchaseRequest;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Actions\Action;
use Filament\Tables\Table;
use Filament\Forms\Components\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Filament\Notifications\Notification;

class PurchaseRequestResource extends Resource implements HasShieldPermissions
{
    /** view_all: permintaan semua orang; approve: tombol Approve dan Reject. */
    public static function getPermissionPrefixes(): array
    {
        return [...Utils::getGeneralResourcePermissionPrefixes(static::class), 'view_all', 'approve'];
    }

    protected static ?string $model = PurchaseRequest::class;
    protected static ?string $navigationLabel = 'Purchase Request';
    protected static ?string $navigationIcon = 'heroicon-o-scissors';


    public static function getNavigationGroup(): ?string
    {
        return __("Management");
    }

    public static function getBreadcrumb(): string
    {
        return 'Purchase Request'; // Ganti dengan nama breadcrumb yang Anda inginkan
    }


    public static function form(Form $form): Form

{
    return $form
        ->schema([
            Forms\Components\Hidden::make('requested_by')
            ->default(fn () => auth()->id()) // Memastikan ID user yang login digunakan
            ->dehydrated()
            ->required(),

            Forms\Components\TextInput::make('item_name')
                ->required()
                ->label('Nama Barang')
                ->placeholder('Contoh: Laptop Dell Inspiron')
                ->helperText('Masukkan nama barang yang ingin dibeli'),

            Forms\Components\TextInput::make('quantity')
                ->numeric()
                ->required()
                ->label('Jumlah')
                ->placeholder('Contoh: 2')
                ->helperText('Jumlah barang yang ingin dibeli'),

            Forms\Components\Textarea::make('description')
                ->label('Deskripsi Barang')
                ->placeholder('Contoh: Laptop untuk keperluan kantor dengan spesifikasi RAM 8GB, SSD 512GB')
                ->helperText('Deskripsikan barang secara detail'),

            Forms\Components\TextInput::make('reference_link')
                ->url()
                ->label('Link Referensi')
                ->placeholder('Contoh: https://www.tokopedia.com/laptop-dell')
                ->helperText('Tambahkan link marketplace atau referensi lainnya'),

            Forms\Components\TextInput::make('price')
                ->numeric()
                ->prefix('Rp')
                ->label('Harga')
                ->placeholder('Contoh: 7500000')
                ->helperText('Masukkan harga barang tanpa titik/koma'),

            Forms\Components\Select::make('status')
                ->options(PurchaseRequest::STATUS_LABELS)
                ->default('pending')
                ->hidden()
                ->label('Status'),

            Forms\Components\Textarea::make('reason')
                ->label('Alasan')
                ->placeholder('Contoh: Barang ini dibutuhkan segera untuk proyek baru')
                ->helperText('Berikan alasan jika permintaan ini disetujui atau ditolak')
                ->hidden(fn ($get) => $get('status') === 'pending')
                ->required(fn ($get) => in_array($get('status'), ['approved', 'rejected'])),
        ]);
}


    /** Tanpa izin view_all_purchase::request hanya data milik sendiri, di daftar maupun lewat URL edit. */
    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()->when(! $user?->can('view_all_purchase::request'), fn (Builder $query) => $query->where('requested_by', $user?->id));
    }

    public static function table(Table $table): Table
    {
        return $table
        ->modifyQueryUsing(fn (Builder $query) => $query->with(['user']))
        
            ->columns([
                Tables\Columns\TextColumn::make('item_name')
                ->label('Nama Barang')
                ->searchable(),
            
                Tables\Columns\TextColumn::make('quantity')
                ->label('Jumlah'),
            
                Tables\Columns\TextColumn::make('price')
                ->rupiah()
                ->label('Harga'),

                Tables\Columns\TextColumn::make('reference_link')
                ->label('Link Referensi')
                ->url(fn ($record) => $record->reference_link, true)
                ->limit(30),

                Tables\Columns\TextColumn::make('status')
                ->label('Status')
                ->sortable()
                ->badge()
                ->formatStateUsing(fn ($state) => PurchaseRequest::statusLabel($state))
                ->color(fn ($record) => ColorHelper::status(PurchaseRequest::statusLabel($record->status)))
                ->tooltip(fn($record) => $record?->status === 'rejected' ? $record->reason : null) // Tooltip hanya saat Rejected
                ->wrap()
                ->alignment('center'), // Menengahkan teks
            

            Tables\Columns\TextColumn::make('user.firstname')
                ->label('User Request')
                ->sortable()
                ->searchable(),
            
            
            Tables\Columns\TextColumn::make('created_at')
                ->label('Tanggal Request')
                ->dateTime('d M Y, H:i')
                ->sortable(),

            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options(PurchaseRequest::STATUS_LABELS),
            ])
            ->actions([
            Tables\Actions\Action::make('approve')
                ->label('Approve')
                ->action(function ($record) {
                    $record->update(['status' => 'approved']);

                    Notification::make()
                        ->title('Purchase Request Disetujui')
                        ->body("Permintaan {$record->item_name} telah disetujui.")
                        ->success()
                        ->sendToDatabase($record->user);
                })
                ->requiresConfirmation()
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->hidden(fn ($record) => ! auth()->user()?->can('approve_purchase::request') || $record->status !== 'pending'),

            Tables\Actions\Action::make('reject')
                ->label('Reject')
                ->action(function ($record, array $data) {
                    $record->update([
                        'status' => 'rejected',
                        'reason' => $data['reason'],
                    ]);

                    Notification::make()
                        ->title('Purchase Request Ditolak')
                        ->body("Permintaan {$record->item_name} ditolak. Alasan: {$data['reason']}")
                        ->warning()
                        ->sendToDatabase($record->user);
                })
                ->form([
                    Forms\Components\Textarea::make('reason')
                        ->label('Alasan Penolakan')
                        ->required()
                        ->placeholder('Berikan alasan mengapa permintaan ini ditolak'),
                ])
                ->requiresConfirmation()
                ->color('danger')
                ->icon('heroicon-o-x-circle')
                ->hidden(fn ($record) => ! auth()->user()?->can('approve_purchase::request') || $record->status !== 'pending'),



                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPurchaseRequests::route('/'),
            'create' => Pages\CreatePurchaseRequest::route('/create'),
            'edit' => Pages\EditPurchaseRequest::route('/{record}/edit'),
        ];
    }
}
