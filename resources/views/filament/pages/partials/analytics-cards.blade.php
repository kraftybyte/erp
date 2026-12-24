{{-- Kartu angka di atas tiap tab Analytics: icon, label, value, tone (opsional), note (opsional). --}}
<div class="top-stats-grid @if(count($cards) === 3) three-stats @endif">
    @foreach($cards as $card)
        <div class="card stat-mini">
            <div class="stat-mini-content">
                <span class="stat-mini-label">@svg('heroicon-o-' . $card['icon'], 'stat-icon') {{ $card['label'] }}</span>
                <span class="stat-mini-value @isset($card['tone']) text-{{ $card['tone'] }} @endisset">{{ $card['value'] }}</span>
                @isset($card['note'])<small style="color:var(--an-muted);">{{ $card['note'] }}</small>@endisset
            </div>
        </div>
    @endforeach
</div>
