{{-- Tab Proyeksi Advance: $data dari AnalyticsDashboard::getProjectionData(). --}}
@php
    $rp         = fn ($value) => \App\Helpers\Money::rupiah($value);
    $projection = \App\Services\AdvanceProjection::class;
@endphp

@include('filament.pages.partials.analytics-cards', ['cards' => [
    ['icon' => 'calendar', 'label' => 'Perlu uang bulan ini', 'value' => $rp($data['now']['need']), 'tone' => 'warning', 'note' => 'Project selesai ' . now()->locale('id')->translatedFormat('F Y')],
    ['icon' => 'calendar-days', 'label' => 'Perlu uang seluruhnya', 'value' => $rp($data['dated']['need']), 'tone' => 'danger', 'note' => 'Semua project yang belum lewat tanggal selesai'],
    ['icon' => 'question-mark-circle', 'label' => 'Belum pasti', 'value' => $rp($data['unsure']['need']), 'note' => 'Project sudah lewat, atau tanpa tanggal selesai'],
    ['icon' => 'wallet', 'label' => 'Sisa plafon berjalan', 'value' => $rp($data['all']['left']), 'tone' => 'info', 'note' => $data['all']['count'] . ' advance, sekarang'],
]])

<p class="text-sm mb-section" style="color:var(--an-muted);">
    Keadaan sekarang, tidak mengikuti periode di atas. Sisa plafon = nominal advance − nota yang sudah masuk. Perlu uang = yang belum keluar dari kantor;
    advance yang sudah dibayar di depan tidak dihitung lagi. Pengajuan yang belum disetujui ditulis terpisah.
</p>

<div class="card mb-section">
    <div class="card-header">
        <h3><x-heroicon-o-calendar-days class="stat-icon" /> Per bulan project selesai</h3>
        <span class="badge-count">{{ $data['all']['count'] }} advance</span>
    </div>
    <div class="table-wrapper">
        <table class="data-table">
            <thead><tr><th>Project selesai</th><th style="text-align:right;">Advance</th><th style="text-align:right;">Sisa plafon</th><th style="text-align:right;">Perlu uang</th><th style="text-align:right;">Menunggu persetujuan</th></tr></thead>
            <tbody>
                @forelse($data['groups'] as $key => $rows)
                    @php $sum = $projection::totals($rows); @endphp
                    <tr>
                        <td><strong>{{ $projection::label($key) }}</strong></td>
                        <td style="text-align:right;">{{ $sum['count'] }}</td>
                        <td style="text-align:right;">{{ $rp($sum['left']) }}</td>
                        <td style="text-align:right;"><strong>{{ $rp($sum['need']) }}</strong></td>
                        <td style="text-align:right;">{{ $sum['pending'] > 0 ? $rp($sum['pending']) : '-' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5"><div class="empty-state"><div class="empty-state-text">Tidak ada advance berjalan yang masih punya sisa</div></div></td></tr>
                @endforelse
            </tbody>
            @if($data['groups']->isNotEmpty())
                <tfoot><tr>
                    <td><strong>Total</strong></td>
                    <td style="text-align:right;"><strong>{{ $data['all']['count'] }}</strong></td>
                    <td style="text-align:right;"><strong>{{ $rp($data['all']['left']) }}</strong></td>
                    <td style="text-align:right;"><strong>{{ $rp($data['all']['need']) }}</strong></td>
                    <td style="text-align:right;"><strong>{{ $data['all']['pending'] > 0 ? $rp($data['all']['pending']) : '-' }}</strong></td>
                </tr></tfoot>
            @endif
        </table>
    </div>
</div>

@foreach($data['groups'] as $key => $rows)
    <div class="card mb-section" wire:key="proyeksi-{{ $key }}">
        <div class="card-header">
            <h3><x-heroicon-o-clipboard-document-list class="stat-icon" /> {{ $projection::label($key) }}</h3>
            <span class="badge-count">{{ $rows->count() }}</span>
        </div>
        @if(in_array($key, [$projection::LATE, $projection::UNDATED], true))
            <p class="text-sm" style="color:var(--an-muted); padding:.75rem .85rem;">
                {{ $key === $projection::LATE
                    ? 'Kalau belanjanya sudah tidak ada, selesaikan advance-nya supaya sisa plafonnya tidak terhitung lagi.'
                    : 'Isi tanggal selesai di project-nya (atau pilih project di advance) supaya masuk ke bulannya.' }}
            </p>
        @endif
        <div class="table-wrapper">
            <table class="data-table" style="min-width:900px;">
                <thead><tr><th>Advance</th><th>Selesai</th><th style="text-align:right;">Plafon</th><th style="text-align:right;">Nota masuk</th><th style="text-align:right;">Sisa plafon</th><th style="text-align:right;">Sudah dibayar</th><th style="text-align:right;">Perlu uang</th></tr></thead>
                <tbody>
                    @foreach($rows as $row)
                        @php $advance = $row['advance']; @endphp
                        <tr>
                            <td style="white-space:normal; min-width:16rem;">
                                <a href="{{ \App\Filament\Resources\AdvanceResource::getUrl('view', ['record' => $advance]) }}"><strong>#{{ $advance->id }} · {{ $advance->projectLabel() }}</strong></a><br>
                                <span style="color:var(--an-muted);">{{ Str::limit(strip_tags((string) $advance->keterangan_advance), 80) }} · {{ $advance->user?->fullName ?? 'Tanpa nama' }} · {{ $row['pending'] ? 'Menunggu persetujuan' : $advance->getStatusLabel() }}</span>
                            </td>
                            <td>{{ $row['end']?->format('d/m/Y') ?? '-' }}</td>
                            <td style="text-align:right;">{{ $rp($row['plafon']) }}</td>
                            <td style="text-align:right;">{{ $rp($row['realized']) }}</td>
                            <td style="text-align:right;">{{ $rp($row['left']) }}</td>
                            <td style="text-align:right;">{{ $rp($row['paid']) }}</td>
                            <td style="text-align:right;"><strong>{{ $rp($row['need']) }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endforeach
