<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // Foto nota dirapikan seperti scan; nyala = perilaku sebelumnya.
        if (! $this->migrator->exists('general.receipt_enhance')) {
            $this->migrator->add('general.receipt_enhance', true);
        }
    }
};
