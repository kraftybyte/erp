<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // Rekening bank yang dipotong nota tanpa Kas Kecil; kosong = Kas Kecil.
        if (! $this->migrator->exists('general.nota_account_id')) {
            $this->migrator->add('general.nota_account_id', null);
        }
    }
};
