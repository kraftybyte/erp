<?php

namespace App\Services;

use App\Models\Advance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Perkiraan uang yang masih dibutuhkan advance berjalan, per bulan selesainya
 * project. Hanya membaca.
 *
 * - sisa plafon: nominal advance dikurangi realisasi (nota);
 * - perlu uang: yang belum keluar dari kantor, yaitu nominal advance (atau
 *   realisasinya bila sudah lebih besar) dikurangi yang sudah dibayar. Advance
 *   yang dibayar penuh di depan masih punya sisa plafon, tapi tidak perlu uang lagi.
 */
class AdvanceProjection
{
    /** Project sudah selesai atau lewat tanggal selesainya; sisa plafonnya belum tentu terpakai. */
    public const LATE = 'lewat';

    public const UNDATED = 'tanpa-tanggal';

    /**
     * @return Collection<string, Collection<int, array{advance: Advance, end: ?Carbon, plafon: float, realized: float, left: float, paid: float, need: float, pending: bool}>>
     *         "2026-12" (urut), lalu LATE dan UNDATED bila ada
     */
    public function groups(): Collection
    {
        $order = [self::LATE => 'x', self::UNDATED => 'y'];

        return Advance::with('project.deal', 'user', 'realizasis.items')
            ->whereNotIn('status', [Advance::STATUS_SELESAI, Advance::STATUS_DITOLAK])
            ->get()
            ->map(fn (Advance $advance) => $this->row($advance))
            ->filter(fn (array $row) => $row['left'] > 0 || $row['need'] > 0)
            ->sortBy(fn (array $row) => ($row['end']?->toDateString() ?? '9999') . sprintf('%010d', $row['advance']->id))
            ->groupBy(fn (array $row) => $this->bucket($row))
            ->sortBy(fn (Collection $rows, string $key) => $order[$key] ?? $key);
    }

    public static function label(string $group): string
    {
        return match ($group) {
            self::LATE    => 'Project sudah selesai / lewat tanggal',
            self::UNDATED => 'Belum ada tanggal selesai',
            default       => Carbon::createFromFormat('!Y-m', $group)->locale('id')->translatedFormat('F Y'),
        };
    }

    /** @return array{count: int, left: float, need: float, pending: float} */
    public static function totals(Collection $rows): array
    {
        [$pending, $approved] = $rows->partition('pending');

        return [
            'count'   => $rows->count(),
            'left'    => (float) $approved->sum('left'),
            'need'    => (float) $approved->sum('need'),
            'pending' => (float) $pending->sum('need'),
        ];
    }

    private function row(Advance $advance): array
    {
        $plafon   = (float) $advance->amount;
        $realized = $advance->realizedTotal();
        $paid     = (float) $advance->paid;

        // Data lama yang dibayar di depan kadang tidak mengisi paid (sama dengan FinanceOverview).
        if ($paid <= 0 && ! $advance->paysParallel() && in_array($advance->status, AdvanceParallel::REALIZING, true)) {
            $paid = $plafon;
        }

        // Siap Diselesaikan: tidak ada nota lagi, tinggal melunasi yang sudah direalisasi.
        $closing  = $advance->status === Advance::STATUS_READY_TO_CLOSE;

        return [
            'advance'  => $advance,
            'end'      => $advance->project?->timeline_selesai,
            'plafon'   => $plafon,
            'realized' => $realized,
            'left'     => $closing ? 0.0 : max(round($plafon - $realized, 2), 0.0),
            'paid'     => $paid,
            'need'     => max(round(($closing ? $realized : max($plafon, $realized)) - $paid, 2), 0.0),
            'pending'  => $advance->status === Advance::STATUS_PENDING,
        ];
    }

    private function bucket(array $row): string
    {
        $project = $row['advance']->project;
        $done    = in_array(strtolower((string) $project?->status), ['completed', 'selesai', 'done'], true) || $project?->deal?->status === 'Selesai';

        return match (true) {
            $done || $row['end']?->lt(today()) => self::LATE,
            $row['end'] === null               => self::UNDATED,
            default                            => $row['end']->format('Y-m'),
        };
    }
}
