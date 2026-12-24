<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Semua halaman resource bisa dibuka, dan kolom ketiknya tidak mengirim form per ketikan. */
class AllFormsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_semua_form_terbuka_dan_tidak_mengirim_per_ketikan(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $user = User::forceCreate([
            'username' => 'af_' . Str::lower(Str::random(8)), 'firstname' => 'Tes', 'lastname' => 'Form',
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'), 'is_active' => true, 'push_enabled' => false,
        ]);
        $user->assignRole('super_admin');
        $this->actingAs($user);

        $problems = [];
        $opened   = 0;

        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $record = $resource::getEloquentQuery()->latest($resource::getEloquentQuery()->getModel()->getQualifiedKeyName())->first();

            foreach ($resource::getPages() as $name => $registration) {
                $page   = $registration->getPage();
                $params = collect(method_exists($page, 'mount') ? (new \ReflectionMethod($page, 'mount'))->getParameters() : [])
                    ->contains(fn ($parameter) => $parameter->getName() === 'record') ? ['record' => $record] : [];

                if ($params && ! $record) {
                    continue;
                }

                // Halaman bawaan menerima kunci; sebagian halaman buatan sendiri menerima modelnya.
                $html  = null;
                $error = null;

                foreach ($params ? [['record' => $record->getRouteKey()], ['record' => $record]] : [[]] as $attempt) {
                    try {
                        $html = Livewire::test($page, $attempt)->html();
                        $opened++;
                        break;
                    } catch (\Throwable $e) {
                        $error ??= $e;
                    }
                }

                if ($html === null) {
                    $problems[] = "{$page}: " . Str::limit($error->getMessage(), 300);

                    continue;
                }

                // Hanya kolom form (data.*); form kontrak memang live dengan jeda 600 ms untuk pratinjaunya.
                preg_match_all('/<(?:input|textarea)\b[^>]*wire:model\.live(?!\.debounce\.600)[^=]*="(data\.[^"]+)"[^>]*>/s', $html, $live);

                foreach ($live[0] as $i => $tag) {
                    if (! preg_match('/type="(checkbox|radio|date|datetime-local|color)"|readonly|disabled="/', $tag)) {
                        $problems[] = "{$page}: {$live[1][$i]} dikirim per ketikan";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($problems)));
        $this->assertGreaterThan(40, $opened);
    }
}
