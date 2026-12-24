<?php

namespace App\Models;

use App\Filament\Resources\ProductResource\Pages\ListProducts;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;



class Leads extends Model
{
    use HasFactory;

    protected $table = 'leads';
    
    protected $fillable = [
        'nama_pic',
        'nama_perusahaan',
        'email',
        'telephone',
        'source',
        'status',
        'is_converted',
        'product_id',
    ];

    /** Email tidak wajib: kosong disimpan sebagai "-", dari form, convert, import, maupun otomatis. */
    protected static function booted(): void
    {
        // Tanpa nilai balik: nilai balik menghentikan listener saving lainnya.
        static::saving(function (self $record): void {
            $record->email = filled($record->email) ? trim($record->email) : '-';
        });
    }

    public function product()
    {
        return $this->belongsToMany(Product::class, 'lead_product', 'lead_id', 'product_id');
    }

    public function deal()
    {
        return $this->hasOne(Deal::class); // A Lead can be converted to one Deal
    }
}
