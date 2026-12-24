<?php

namespace App\Filament\Resources\QuotationResource\Pages;

use App\Filament\Resources\DealResource;
use App\Filament\Resources\QuotationResource;
use App\Helpers\ClientLabel;
use Filament\Resources\Pages\CreateRecord;
use Livewire\Attributes\Locked;

class CreateQuotation extends CreateRecord
{
    protected static string $resource = QuotationResource::class;

    /** Deal asal bila dibuka dari tab Quotation di sebuah Deal. */
    #[Locked]
    public ?int $dealId = null;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function afterFill(): void
    {
        $deal = DealResource::getEloquentQuery()->find(request()->query('deal'));

        if (! $deal) {
            return;
        }

        $this->dealId                  = $deal->id;
        $this->data['nama_perusahaan'] = $deal->nama_perusahaan;
        $this->data['nama_pic']        = $deal->nama_pic;
        $this->data['telephone']       = $deal->telephone;
        $this->data['email']           = ClientLabel::email($deal->email);
    }

    protected function afterCreate(): void
    {
        if ($this->dealId) {
            $this->record->forceFill(['deal_id' => $this->dealId])->saveQuietly();
        }
    }
}
