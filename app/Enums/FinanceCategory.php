<?php

namespace App\Enums;

/**
 * Kategori pengajuan expense dan advance. Dipakai form Filament dan bot
 * Telegram, jadi daftar ini satu-satunya tempat menambah kategori.
 */
enum FinanceCategory: string
{
    case Marketing = 'Marketing';
    case Transport = 'Transport';
    case OperasionalKantor = 'Operasional Kantor';
    case Komunikasi = 'Komunikasi';
    case Software = 'Software';
    case Entertainment = 'Entertainment';
    case ProjectSupport = 'Project Support';
    case BiayaLain = 'Biaya Lain';
    case Gaji = 'Gaji';
    case Lembur = 'Lembur';
    case FeeFreelance = 'Fee Freelance';

    public static function options(): array
    {
        return array_column(self::cases(), 'value', 'value');
    }

    /**
     * Pembayaran ke orang (dicatat dari mutasi rekening); tidak dibayar dari petty cash.
     *
     * @return array<int, string>
     */
    public static function payroll(): array
    {
        return [self::Gaji->value, self::Lembur->value, self::FeeFreelance->value];
    }
}
