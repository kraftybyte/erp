{{-- Satu advance: angka utama dan semua struknya. $advanceReport = AnalyticsDashboard::getAdvanceReport(). --}}
<div class="top-stats-grid three-stats" style="margin-bottom:0;">
    @foreach($advanceReport['cards'] as $card)
        <div class="card stat-mini">
            <div class="sr-kpi">
                <span class="sr-kpi-label">{{ $card['label'] }}</span>
                <span class="sr-kpi-value sr-tone-{{ $card['tone'] }}">{{ \App\Helpers\Money::rupiah($card['value']) }}</span>
                <span class="sr-kpi-note">{{ $card['note'] }}</span>
            </div>
        </div>
    @endforeach
</div>

<div class="card">
    <div class="card-header">
        <h3><x-heroicon-o-receipt-percent class="stat-icon" /> Struk</h3>
        <span class="badge-count">{{ count($advanceReport['items']) }}</span>
    </div>
    <div class="card-body" style="padding:0;">
        @if(count($advanceReport['items']))
            <div class="table-wrapper">
                <table class="data-table sr-table">
                    <thead>
                        <tr><th>Tanggal</th><th>Barang / jasa</th><th class="num">Nominal</th><th>Bukti</th></tr>
                    </thead>
                    <tbody>
                        @foreach($advanceReport['items'] as $item)
                            <tr>
                                <td>
                                    {{ $item['date'] ? \Carbon\Carbon::parse($item['date'])->locale('id')->translatedFormat('j M Y') : '-' }}
                                    @unless($item['dated'])<span class="sr-sub">tanggal upload</span>@endunless
                                </td>
                                <td class="wrap">
                                    {{ $item['name'] }}
                                    @if($item['qty'] != 1)<span class="sr-sub">{{ \App\Helpers\Money::qty($item['qty']) }} × {{ \App\Helpers\Money::rupiah($item['price']) }}</span>@endif
                                    @if($item['description'] !== '')<span class="sr-sub">{{ $item['description'] }}</span>@endif
                                </td>
                                <td class="num">{{ \App\Helpers\Money::rupiah($item['amount']) }}</td>
                                <td>
                                    @forelse($item['files'] as $file)
                                        <a class="sr-link" href="{{ $file['url'] }}" target="_blank" rel="noopener" title="{{ $file['name'] }}">Lihat{{ count($item['files']) > 1 ? ' ' . $loop->iteration : '' }}</a>@if(! $loop->last) · @endif
                                    @empty
                                        <span class="sr-sub">-</span>
                                    @endforelse
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="2">Total</td>
                            <td class="num">{{ \App\Helpers\Money::rupiah(collect($advanceReport['items'])->sum('amount')) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @else
            <p class="sr-empty" style="padding:1rem;">Belum ada struk untuk advance ini.</p>
        @endif
    </div>
</div>
