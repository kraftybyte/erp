{{-- Rekening dan Kas Kecil dengan saldonya; $moves: tampilkan masuk/keluar pada periode. --}}
<div class="account-list">
    @forelse($accounts as $account)
        <div class="account-row">
            <div>
                <div style="font-weight:600;color:var(--an-strong);">{{ $account->name }}</div>
                <small style="color:var(--an-soft);">
                    {{ $account->type === \App\Models\PaymentAccount::TYPE_KAS_KECIL
                        ? 'Kas Kecil' . ($account->account_holder ? ' · ' . $account->account_holder : '')
                        : (implode(' - ', array_filter([$account->bank_name, $account->account_number])) ?: 'Kas') }}
                </small>
            </div>
            <div class="text-right">
                <div class="account-balance">{{ \App\Helpers\Money::signed($account->available_balance) }}</div>
                @if($moves ?? false)
                    <small><span class="text-success">+{{ \App\Helpers\Money::short($account->period_in) }}</span> · <span class="text-danger">−{{ \App\Helpers\Money::short($account->period_out) }}</span></small>
                @endif
            </div>
        </div>
    @empty
        <div class="empty-state"><div class="empty-state-text">Belum ada rekening aktif</div></div>
    @endforelse
</div>
