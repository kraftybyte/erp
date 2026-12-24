{{-- Kartu berisi daftar label dan angka: title, icon, rows (label, value, small, tone), empty (opsional). --}}
<div class="card">
    <div class="card-body">
        <h3 class="card-body-title">@svg('heroicon-o-' . $icon, 'section-icon') {{ $title }}</h3>
        <div class="mini-stats">
            @forelse($rows as $row)
                <div class="mini-stat">
                    <span class="mini-stat-label">{{ $row['label'] }}</span>
                    <span class="mini-stat-value @isset($row['tone']) text-{{ $row['tone'] }} @endisset">
                        {{ $row['value'] }}
                        @isset($row['small'])<small style="color:var(--an-muted);">({{ $row['small'] }})</small>@endisset
                    </span>
                </div>
            @empty
                <div class="empty-state"><div class="empty-state-text">{{ $empty ?? 'Belum ada data' }}</div></div>
            @endforelse
        </div>
    </div>
</div>
