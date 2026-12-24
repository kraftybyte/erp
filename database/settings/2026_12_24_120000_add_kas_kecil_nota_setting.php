<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // Nota langsung memotong Kas Kecil; mati = alur sebelumnya (Finance menekan Bayar).
        if (! $this->migrator->exists('general.kas_kecil_nota')) {
            $this->migrator->add('general.kas_kecil_nota', false);
        }
    }
};
