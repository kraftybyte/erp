{{-- Daftar batang: $rows dari AnalyticsDashboard::shares() (label, amount, share). --}}
@if(count($rows))
    <ul class="sr-bars">
        @foreach($rows as $row)
            <li class="sr-row">
                <span class="sr-row-label" title="{{ $row['label'] }}">{{ $row['label'] }}</span>
                <span class="sr-row-value">{{ \App\Helpers\Money::short($row['amount']) }} <small>{{ $row['share'] }}%</small></span>
                <span class="sr-bar" aria-hidden="true"><span style="width: {{ max($row['share'], 1) }}%"></span></span>
            </li>
        @endforeach
    </ul>
@else
    <p class="sr-empty">Belum ada pengeluaran di periode ini.</p>
@endif
