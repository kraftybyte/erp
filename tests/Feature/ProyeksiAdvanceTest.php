<?php

namespace Tests\Feature;

use App\Filament\Pages\AnalyticsDashboard;
use App\Models\Advance;
use App\Models\Project;
use App\Models\Realisasi;
use App\Models\User;
use App\Services\AdvanceProjection;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Proyeksi uang advance per bulan project selesai dan sisa plafonnya. */
class ProyeksiAdvanceTest extends TestCase
{
    use DatabaseTransactions;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::fake();
        $this->finance = $this->user('Finance');
        $this->actingAs($this->finance);
    }

    public function test_sisa_plafon_dan_uang_yang_perlu_per_advance(): void
    {
        $end = now()->addMonthsNoOverflow(3);

        // Plafon 10 jt, nota 4 jt yang sudah memotong rekening: perlu 6 jt lagi.
        $running = $this->advance($end, ['pay_parallel' => true, 'paid' => 4_000_000, 'status' => Advance::STATUS_REALIZED_USER], 4_000_000);
        // Dibayar penuh di depan: plafon tersisa 7 jt, tapi tidak perlu uang lagi.
        $upfront = $this->advance($end, ['paid' => 10_000_000, 'status' => Advance::STATUS_DIBAYARKAN], 3_000_000);
        // Data lama: sudah Dibayarkan tapi kolom paid kosong, bukan kebutuhan baru.
        $old = $this->advance($end, ['paid' => null, 'status' => Advance::STATUS_DIBAYARKAN], 9_000_000);
        // Nota melebihi plafon: tidak ada sisa plafon, kelebihannya masih harus dibayar.
        $over = $this->advance($end, ['paid' => 10_000_000, 'status' => Advance::STATUS_REALIZED_USER], 11_500_000);
        // Belum disetujui: terpisah dari yang pasti.
        $pending = $this->advance($end, ['status' => Advance::STATUS_PENDING]);
        // Siap diselesaikan: sisa plafonnya tidak akan dipakai.
        $closing = $this->advance($end, ['paid' => 2_000_000, 'status' => Advance::STATUS_READY_TO_CLOSE], 2_000_000);
        $closed  = $this->advance($end, ['paid' => 1_000_000, 'status' => Advance::STATUS_SELESAI], 1_000_000);

        $rows = app(AdvanceProjection::class)->groups()[$end->format('Y-m')]
            ->filter(fn ($row) => $row['advance']->user_id === $this->finance->id)->keyBy(fn ($row) => $row['advance']->id);

        $this->assertSame([6_000_000.0, 6_000_000.0], [$rows[$running->id]['left'], $rows[$running->id]['need']]);
        $this->assertSame([7_000_000.0, 0.0], [$rows[$upfront->id]['left'], $rows[$upfront->id]['need']]);
        $this->assertSame([0.0, 1_500_000.0], [$rows[$over->id]['left'], $rows[$over->id]['need']]);
        $this->assertSame([1_000_000.0, 0.0], [$rows[$old->id]['left'], $rows[$old->id]['need']]);
        $this->assertFalse($rows->has($closing->id) || $rows->has($closed->id));
        $this->assertSame(['count' => 5, 'left' => 14_000_000.0, 'need' => 7_500_000.0, 'pending' => 10_000_000.0], AdvanceProjection::totals($rows));
        $this->assertTrue($rows[$pending->id]['pending']);
    }

    public function test_dikelompokkan_menurut_bulan_project_selesai(): void
    {
        $today   = $this->advance(now());
        $next    = $this->advance(now()->addMonthNoOverflow());
        $late    = $this->advance(now()->subDay());
        $done    = $this->advance(now()->addMonthNoOverflow(), project: ['status' => 'completed']);
        $undated = $this->advance(null);
        $orphan  = $this->advance(null, ['project_id' => null]);

        $groups = app(AdvanceProjection::class)->groups();
        $where  = fn (Advance $advance) => $groups->search(fn ($rows) => $rows->contains(fn ($row) => $row['advance']->is($advance)));

        $this->assertSame(now()->format('Y-m'), $where($today));
        $this->assertSame(now()->addMonthNoOverflow()->format('Y-m'), $where($next));
        $this->assertSame([AdvanceProjection::LATE, AdvanceProjection::LATE], [$where($late), $where($done)]);
        $this->assertSame([AdvanceProjection::UNDATED, AdvanceProjection::UNDATED], [$where($undated), $where($orphan)]);
        $this->assertSame([AdvanceProjection::LATE, AdvanceProjection::UNDATED], $groups->keys()->slice(-2)->values()->all());
        $this->assertSame($groups->keys()->slice(0, -2)->sort()->values()->all(), $groups->keys()->slice(0, -2)->values()->all());

        Livewire::withQueryParams(['activeTab' => 'projection'])->test(AnalyticsDashboard::class)->assertOk()
            ->assertSee("#{$next->id}")->assertSee('Belum ada tanggal selesai')->assertSee('Project sudah selesai / lewat tanggal');
    }

    private function advance(?\Carbon\CarbonInterface $end, array $attributes = [], float $nota = 0, array $project = []): Advance
    {
        $project = Project::create($project + ['nama_project' => 'Booth Uji', 'nama_perusahaan' => 'PT Uji ' . Str::random(6), 'status' => 'in_progress', 'timeline_selesai' => $end]);

        // Tanpa event: status dan pembayaran diuji apa adanya, bukan alur persetujuannya.
        $advance = Advance::withoutEvents(fn () => Advance::forceCreate($attributes + [
            'user_id' => $this->finance->id, 'project_id' => $project->id, 'submission_date' => now(), 'keterangan_advance' => 'Material',
            'category' => 'Produksi', 'amount' => 10_000_000, 'paid' => 0, 'status' => Advance::STATUS_DISETUJUI,
        ]));

        if ($nota > 0) {
            Realisasi::create(['advance_id' => $advance->id, 'batch_number' => 1, 'uploaded_by' => $this->finance->id])
                ->items()->create(['name' => 'Nota', 'quantity' => 1, 'price' => $nota, 'subtotal' => $nota, 'receipt_date' => now()]);
        }

        return $advance;
    }

    private function user(string $role): User
    {
        $user = User::forceCreate([
            'username' => 'pa_' . Str::lower(Str::random(8)), 'firstname' => 'Tes', 'lastname' => 'Proyeksi',
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'),
            'is_active' => true, 'push_enabled' => false, 'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }
}
