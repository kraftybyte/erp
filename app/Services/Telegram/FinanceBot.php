<?php

namespace App\Services\Telegram;

use App\Helpers\ClientLabel;
use App\Models\Advance;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\User;
use App\Services\FinanceAdvisor;
use App\Services\FinanceExport;
use App\Services\ReportPdfBuilder;
use App\Services\FinanceOverview;
use App\Services\InvoicePayment;
use App\Services\ReportPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use App\Services\FakturCollector;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Bot laporan keuangan: invoice masuk, expense, dan advance — seluruh waktu
 * atau per periode yang dipilih (📅 Periode / /periode). Bot terpisah dari bot
 * pengajuan (token & webhook sendiri) dan hanya melayani pemegang izin Shield
 * (lihat PERMISSION) — diperiksa ulang di setiap pesan maupun tombol.
 * Satu-satunya yang mengubah data: mencatat pembayaran invoice (/bayar, lihat
 * InvoicePaymentFlow).
 */
class FinanceBot
{
    // Izin Shield (Settings → Roles): laporan = halaman Financial Analytics;
    // /bayar dan /mutasi mencatat uang masuk/keluar = Bank Mutation → Create.
    private const PERMISSION = 'page_AnalyticsDashboard';

    private const RECORD_PERMISSION = 'create_bank::mutation';

    private const SECTIONS = ['ringkasan', 'invoice', 'expense', 'advance', 'piutang', 'pending', 'rekap'];

    /** Batas kirim file bot Telegram 50 MB; ZIP yang lebih besar diunduh dari ERP → Faktur. */
    private const MAX_UPLOAD_BYTES = 49 * 1024 * 1024;

    private const LIST_LIMIT = 10;

    // Berapa lama pilihan periode setiap pengguna diingat.
    private const PERIOD_DAYS = 90;

    private TelegramClient $telegram;

    private InvoicePaymentFlow $payment;

    private BankStatementFlow $statements;

    private ApprovalFlow $approvals;

    // Overview untuk periode chat yang sedang dilayani; diisi render().
    private FinanceOverview $view;

    public function __construct(private FinanceOverview $overview, private FinanceExport $export, InvoicePayment $payments)
    {
        $this->telegram   = TelegramClient::forFinance();
        $this->payment    = new InvoicePaymentFlow($this->telegram, $payments);
        $this->statements = new BankStatementFlow(
            $this->telegram,
            app(\App\Services\BankStatement\StatementReader::class),
            app(\App\Services\BankStatement\MutationMatcher::class),
            app(\App\Services\BankStatement\MutationRecorder::class),
            app(\App\Services\BankStatement\AiReconciler::class),
        );
        $this->approvals = new ApprovalFlow($this->telegram, app(\App\Services\SubmissionDecision::class), app(\App\Services\RealisasiService::class));
    }

    public function handle(array $update): void
    {
        // Telegram mengirim ulang update bila webhook lambat atau gagal.
        if (isset($update['update_id']) && ! Cache::add("telegram:finance-update:{$update['update_id']}", true, now()->addDay())) {
            return;
        }

        $chat = data_get($update, 'message.chat') ?? data_get($update, 'callback_query.message.chat');

        // Angka keuangan tidak boleh tampil di grup.
        if (! isset($chat['id']) || ($chat['type'] ?? null) !== 'private') {
            return;
        }

        $user = $this->userFor($chat['id']);

        if (isset($update['callback_query'])) {
            $this->handleCallback($update['callback_query'], $user);
        } elseif (isset($update['message'])) {
            $this->handleMessage($update['message'], $user);
        }
    }

    private function handleMessage(array $message, ?User $user): void
    {
        $chatId = $message['chat']['id'];

        if ($refusal = $this->refusal($chatId, $user)) {
            $this->telegram->sendMessage($chatId, $refusal);

            return;
        }

        // File atau foto: mutasi rekening untuk dicocokkan dan dicatat.
        if (isset($message['document']) || isset($message['photo'])) {
            if ($this->cannotRecord($chatId, $user)) {
                return;
            }

            $this->approvals->forget($chatId);
            $this->payment->forget($chatId);
            Cache::forget($this->periodAwaitKey($chatId));
            $this->statements->receive($chatId, $message, $user);

            return;
        }

        $text = trim((string) ($message['text'] ?? ''));
        preg_match('/^\/(\w+)/u', $text, $match);
        $command = Str::lower($match[1] ?? 'ringkasan');
        $args    = $match ? trim(Str::after($text, $match[0])) : '';

        // Perintah apa pun menutup isian alasan penolakan: teks berikutnya bukan alasannya lagi.
        if ($match) {
            $this->approvals->forget($chatId);
        }

        if (in_array($command, ['persetujuan', 'approval'], true)) {
            $this->forgetInputs($chatId);
            $this->approvals->pendingList($chatId);

            return;
        }

        if ($command === 'verifikasi') {
            $this->forgetInputs($chatId);
            $this->approvals->verificationList($chatId);

            return;
        }

        if (in_array($command, ['mutasi', 'bayar'], true) && $this->cannotRecord($chatId, $user)) {
            return;
        }

        if ($command === 'mutasi') {
            $this->payment->forget($chatId);
            Cache::forget($this->periodAwaitKey($chatId));
            $this->statements->help($chatId);

            return;
        }

        if ($command === 'bayar') {
            Cache::forget($this->periodAwaitKey($chatId));
            $this->payment->start($chatId, $args);

            return;
        }

        if ($command === 'periode') {
            $this->payment->forget($chatId);

            $args !== ''
                ? $this->setPeriodFromText($chatId, $args, 'ringkasan')
                : $this->showPeriodPicker($chatId, null, 'ringkasan');

            return;
        }

        // Teks biasa: isian pencatatan pembayaran, atau rentang tanggal yang diminta.
        // Pembayaran didahulukan: dulu "25jt" bisa terbaca sebagai tanggal bila
        // pemilih periode sempat dibuka sebelumnya.
        if (! $match) {
            // Kata kunci pencarian invoice untuk satu mutasi rekening.
            if ($this->statements->awaitingText($chatId)) {
                $this->statements->handleText($chatId, $text);

                return;
            }

            // Alasan penolakan setelah menekan ❌ Tolak.
            if ($this->approvals->awaitingText($chatId)) {
                $this->approvals->handleText($chatId, $user, $text);

                return;
            }

            if ($this->payment->awaitingText($chatId)) {
                $this->payment->handleText($chatId, $text);

                return;
            }

            if ($section = Cache::get($this->periodAwaitKey($chatId))) {
                $this->setPeriodFromText($chatId, $text, $section);

                return;
            }
        }

        // Perintah lain menutup isian yang belum selesai.
        $this->statements->stopFinding($chatId);
        $this->approvals->forget($chatId);
        $this->payment->forget($chatId);
        Cache::forget($this->periodAwaitKey($chatId));

        // /analisa [pertanyaan], atau pertanyaan yang diketik langsung.
        if ($command === 'analisa' || (! $match && self::looksLikeQuestion($text))) {
            $this->sendAnalysis($chatId, $command === 'analisa' ? $args : $text);

            return;
        }

        if (in_array($command, ['bantuan', 'help'], true)) {
            $this->telegram->sendMessage($chatId, $this->helpText());

            return;
        }

        if ($command === 'excel') {
            $this->sendExport($chatId);

            return;
        }

        // "/rekap oktober": periode langsung dari perintahnya.
        if ($command === 'rekap' && $args !== '') {
            $this->setPeriodFromText($chatId, $args, 'rekap');

            return;
        }

        // /start dan teks bebas: tampilkan ringkasan.
        $section = in_array($command, self::SECTIONS, true) ? $command : 'ringkasan';

        $this->telegram->sendMessage($chatId, $this->render($section, $chatId), $this->buttons($section, $chatId));
    }

    private function handleCallback(array $callback, ?User $user): void
    {
        $chatId    = $callback['message']['chat']['id'];
        $messageId = $callback['message']['message_id'];
        $data      = (string) ($callback['data'] ?? '');

        if ($this->refusal($chatId, $user) !== null) {
            $this->telegram->answerCallback($callback['id'], 'Tidak punya akses.');
            $this->telegram->removeButtons($chatId, $messageId);

            return;
        }

        // Tombol selain Setujui/Tolak menutup isian alasan penolakan.
        if (! str_starts_with($data, 'apv:')) {
            $this->approvals->forget($chatId);
        }

        if ((str_starts_with($data, 'pay:') || str_starts_with($data, 'mut:')) && ! $user->can(self::RECORD_PERMISSION)) {
            $this->telegram->answerCallback($callback['id'], 'Tidak punya izin mencatat.');

            return;
        }

        if (str_starts_with($data, 'pay:')) {
            Cache::forget($this->periodAwaitKey($chatId));
            $this->payment->handleCallback($callback, $user);

            return;
        }

        if (str_starts_with($data, 'mut:')) {
            $this->statements->handleCallback($callback, $user);

            return;
        }

        if (str_starts_with($data, 'apv:') || str_starts_with($data, 'rlz:')) {
            // ❌ Tolak menunggu alasan: teks berikutnya bukan kata kunci /mutasi atau isian /bayar.
            if (str_starts_with($data, 'apv:no:')) {
                $this->statements->stopFinding($chatId);
                $this->payment->forget($chatId);
                Cache::forget($this->periodAwaitKey($chatId));
            }

            $this->approvals->handleCallback($callback, $user);

            return;
        }

        if ($data === 'fin:analisa') {
            $this->telegram->answerCallback($callback['id'], 'Menyusun analisa…');
            $this->forgetInputs($chatId);
            $this->sendAnalysis($chatId, '');

            return;
        }

        if ($data === 'fin:zip') {
            $this->telegram->answerCallback($callback['id'], 'Menyiapkan file struk…');
            $this->sendReceiptZip($chatId, $user);

            return;
        }

        if ($data === 'fin:excel') {
            $this->telegram->answerCallback($callback['id'], 'Menyiapkan file Excel…');
            $this->sendExport($chatId);

            return;
        }

        $this->telegram->answerCallback($callback['id']);

        // per:<preset>:<bagian> — periode dipilih dari tombol.
        if (str_starts_with($data, 'per:')) {
            [, $preset, $section] = array_pad(explode(':', $data, 3), 3, 'ringkasan');

            if ($period = ReportPeriod::preset($preset)) {
                $this->setPeriod($chatId, $period);
            }

            Cache::forget($this->periodAwaitKey($chatId));
            $this->show($chatId, $messageId, $this->section($section));

            return;
        }

        // fin:periode:<bagian> — buka pilihan periode.
        if (str_starts_with($data, 'fin:periode')) {
            $this->payment->forget($chatId);
            $this->showPeriodPicker($chatId, $messageId, $this->section(Str::after($data, 'fin:periode:')));

            return;
        }

        // Bagian laporan (termasuk "Kembali" dari pemilih periode): isian periode ditutup.
        Cache::forget($this->periodAwaitKey($chatId));
        $this->show($chatId, $messageId, $this->section(Str::after($data, 'fin:')));
    }

    /**
     * Pesan penolakan, atau null bila boleh melihat laporan.
     */
    private function refusal(int|string $chatId, ?User $user): ?string
    {
        if (! $user) {
            return "Akun Telegram ini belum terhubung ke ERP.\n\nBuka ERP → <b>Profil</b> → <b>Hubungkan Telegram</b>, lalu tekan <b>Start</b> di bot pengajuan. Setelah itu bot ini otomatis mengenali akunmu.";
        }

        if (! $user->can(self::PERMISSION)) {
            return 'Bot ini khusus untuk Finance dan Director.';
        }

        return null;
    }

    /**
     * /bayar dan /mutasi mengubah data: butuh izin mencatat, bukan hanya melihat laporan.
     */
    private function cannotRecord(int|string $chatId, User $user): bool
    {
        if ($user->can(self::RECORD_PERMISSION)) {
            return false;
        }

        $this->telegram->sendMessage($chatId, 'Mencatat pembayaran dan mutasi rekening butuh izin <b>Bank Mutation → Create</b> (Settings → Roles).');

        return true;
    }

    private function userFor(int|string $chatId): ?User
    {
        // ID chat pribadi sama dengan ID akun Telegram, jadi sama di semua bot:
        // akun yang dihubungkan lewat bot pengajuan langsung dikenali di sini.
        return User::where('telegram_chat_id', (string) $chatId)->where('is_active', true)->first();
    }

    // =================================================================
    // Periode
    // =================================================================

    private function periodFor(int|string $chatId): ReportPeriod
    {
        return ReportPeriod::fromArray(Cache::get("telegram:finance-period:{$chatId}"));
    }

    private function setPeriod(int|string $chatId, ReportPeriod $period): void
    {
        Cache::put("telegram:finance-period:{$chatId}", $period->toArray(), now()->addDays(self::PERIOD_DAYS));
    }

    private function periodAwaitKey(int|string $chatId): string
    {
        return "telegram:finance-period-await:{$chatId}";
    }

    /**
     * Pilihan periode. Selama ditampilkan, rentang tanggal juga bisa langsung diketik.
     */
    private function showPeriodPicker(int|string $chatId, ?int $messageId, string $section): void
    {
        Cache::put($this->periodAwaitKey($chatId), $section, now()->addMinutes(30));

        $preset = fn (string $key) => ['text' => ReportPeriod::PRESETS[$key], 'callback_data' => "per:{$key}:{$section}"];

        $text = implode("\n", [
            '📅 <b>Pilih periode</b>',
            'Sekarang: <b>' . e($this->periodFor($chatId)->label()) . '</b>',
            '',
            'Pilih di bawah, atau ketik rentang tanggalnya, mis.:',
            '<code>1/10/2026 - 31/10/2026</code>',
            '<code>1 okt - 15 okt</code>',
            '<code>oktober 2026</code>',
        ]);

        $buttons = [
            [$preset('bulan-ini'), $preset('bulan-lalu')],
            [$preset('tahun-ini'), $preset('tahun-lalu')],
            [$preset('semua')],
            [['text' => '⬅️ Kembali', 'callback_data' => "fin:{$section}"]],
        ];

        if ($messageId === null || ! $this->telegram->editMessage($chatId, $messageId, $text, $buttons)) {
            $this->telegram->sendMessage($chatId, $text, $buttons);
        }
    }

    private function setPeriodFromText(int|string $chatId, string $text, string $section): void
    {
        $period = ReportPeriod::parse($text);

        if (! $period) {
            $this->telegram->sendMessage($chatId, "Tanggal tidak terbaca. Contoh: <code>1/10/2026 - 31/10/2026</code>, <code>1 okt - 15 okt</code>, atau <code>oktober 2026</code>.");

            return;
        }

        $this->setPeriod($chatId, $period);
        Cache::forget($this->periodAwaitKey($chatId));

        $section = $this->section($section);
        $this->telegram->sendMessage($chatId, $this->render($section, $chatId), $this->buttons($section, $chatId));
    }

    // =================================================================
    // Tampilan
    // =================================================================

    private function section(string $section): string
    {
        return in_array($section, self::SECTIONS, true) ? $section : 'ringkasan';
    }

    private function show(int|string $chatId, int $messageId, string $section): void
    {
        $text    = $this->render($section, $chatId);
        $buttons = $this->buttons($section, $chatId);

        if (! $this->telegram->editMessage($chatId, $messageId, $text, $buttons)) {
            $this->telegram->sendMessage($chatId, $text, $buttons);
        }
    }

    private function render(string $section, int|string $chatId): string
    {
        $this->view = $this->overview->forPeriod($this->periodFor($chatId));

        $body = match ($section) {
            'invoice' => $this->invoiceSection(),
            'expense' => $this->expenseSection(),
            'advance' => $this->advanceSection(),
            'piutang' => $this->receivablesSection(),
            'pending' => $this->pendingSection(),
            'rekap'   => $this->receiptRecapSection(),
            default   => $this->summarySection(),
        };

        return $body . "\n\n<i>per " . now()->locale('id')->translatedFormat('j M Y, H.i') . '</i>';
    }

    private function buttons(string $current, int|string $chatId): array
    {
        $labels = [
            'ringkasan' => '📊 Ringkasan',
            'invoice'   => '📄 Invoice',
            'expense'   => '💰 Expense',
            'advance'   => '💸 Advance',
            'piutang'   => '⏰ Belum dibayar',
            'pending'   => '⏳ Pending',
            'rekap'     => '🧾 Rekap struk & invoice pembelian',
        ];

        $button = fn (string $section) => [
            'text'          => ($section === $current ? '• ' : '') . $labels[$section],
            'callback_data' => "fin:{$section}",
        ];

        $period = $this->periodFor($chatId)->label();

        return [
            [['text' => "📅 Periode: {$period}", 'callback_data' => "fin:periode:{$current}"]],
            [$button('ringkasan'), $button('invoice')],
            [$button('expense'), $button('advance')],
            [$button('piutang'), $button('pending')],
            [$button('rekap')],
            ...($current === 'rekap' ? [[['text' => "🗂 Unduh semua struk ({$period}, ZIP)", 'callback_data' => 'fin:zip']]] : []),
            [['text' => '🧭 Analisa & prioritas', 'callback_data' => 'fin:analisa']],
            [['text' => '💳 Catat pembayaran invoice', 'callback_data' => 'pay:list']],
            [['text' => "⬇️ Unduh Excel ({$period})", 'callback_data' => 'fin:excel']],
        ];
    }

    private function heading(string $title): array
    {
        return [$title, '📅 <b>' . e($this->view->period()->label()) . '</b>', ''];
    }

    private function summarySection(): string
    {
        $e = $this->view->expenses();
        $a = $this->view->advances();

        $advanceUnpaid = $this->combine($a['pending'], $a['approved']);

        return implode("\n", [
            ...$this->heading('📊 <b>Ringkasan keuangan</b>'),
            ...$this->invoiceTotals(),
            '',
            "💰 <b>Expense</b> — {$e['total']['count']} pengajuan",
            'Total: <b>' . $this->rupiah($e['total']['amount']) . '</b>',
            '',
            "💸 <b>Advance</b> — {$a['total']['count']} pengajuan",
            'Total: <b>' . $this->rupiah($a['total']['amount']) . '</b>',
            'Belum dibayarkan: <b>' . $this->rupiah($advanceUnpaid['amount']) . "</b> ({$advanceUnpaid['count']})",
            'Belum dipertanggungjawabkan: ' . $this->rupiah($a['outstanding']['amount']) . " ({$a['outstanding']['count']})",
            ...($a['owed']['count'] ? ['Realisasi belum dibayar ke karyawan: <b>' . $this->rupiah($a['owed']['amount']) . "</b> ({$a['owed']['count']})"] : []),
            '',
            '<i>ℹ️ Invoice dihitung dari tanggal invoice, tanpa proforma dan yang dibatalkan.',
            'Expense dan advance dihitung dari tanggal pengajuan, tanpa yang ditolak.</i>',
        ]);
    }

    /**
     * Invoice masuk pada periode: total per jenis dan yang belum dibayarkan.
     *
     * @return array<int, string>
     */
    private function invoiceTotals(): array
    {
        $t = $this->view->invoiceTotals();

        $line = fn (string $label, array $kind) => "• {$label}: <b>" . $this->rupiah($kind['amount']) . "</b> ({$kind['count']})";

        return array_values(array_filter([
            "📄 <b>Invoice masuk</b> — {$t['total']['count']} invoice",
            $line('Invoice DP', $t['dp']),
            $line('Invoice full payment', $t['full']),
            // Pelunasan hanya ditampilkan bila ada, agar ringkasannya tetap singkat.
            $t['final']['count'] ? $line('Invoice pelunasan', $t['final']) : null,
            'Total: <b>' . $this->rupiah($t['total']['amount']) . '</b>',
            'Belum dibayarkan: <b>' . $this->rupiah($t['unpaid']['amount']) . "</b> ({$t['unpaid']['count']} invoice)",
        ]));
    }

    private function invoiceSection(): string
    {
        $invoices = $this->view->invoiceRows();
        $lines    = [...$this->heading('📄 <b>Invoice</b>'), ...$this->invoiceTotals()];

        if ($invoices->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '<b>Daftar</b> (terbaru dulu)';

            foreach ($invoices->take(self::LIST_LIMIT) as $invoice) {
                $date = $invoice->date ? Carbon::parse($invoice->date)->locale('id')->translatedFormat('j M') : 'tanpa tanggal';

                $lines[] = '• <b>' . e(ClientLabel::invoice($invoice)) . '</b>'
                    . "\n   {$date} · " . $this->kindLabel($invoice) . ' · ' . $this->rupiah(FinanceOverview::invoiceValue($invoice));
            }

            if ($invoices->count() > self::LIST_LIMIT) {
                $lines[] = '…dan ' . ($invoices->count() - self::LIST_LIMIT) . ' invoice lain (lihat file Excel).';
            }
        }

        $lines[] = '';
        $lines[] = '<i>ℹ️ Nilai = yang ditagih invoice: DP sebesar DP-nya, full payment sebesar totalnya, pelunasan sebesar sisa setelah DP.';
        $lines[] = 'Belum dibayarkan = yang ditagih dikurangi yang sudah dibayar.';
        $lines[] = 'Proforma dan yang dibatalkan tidak dihitung.</i>';

        return implode("\n", $lines);
    }

    private function expenseSection(): string
    {
        $e = $this->view->expenses();

        $lines = [
            ...$this->heading('💰 <b>Expense</b>'),
            'Total: <b>' . $this->rupiah($e['total']['amount']) . "</b> ({$e['total']['count']} pengajuan)",
        ];

        if ($e['rejected']['count']) {
            $lines[] = '<i>Ditolak, tidak dihitung: ' . $this->rupiah($e['rejected']['amount']) . " ({$e['rejected']['count']})</i>";
        }

        $lines = [...$lines, '', '<b>Per kategori</b>', ...$this->topList(
            $this->view->expenseByCategory(),
            fn (array $row) => $this->rupiah($row['amount']) . " ({$row['count']})"
        )];

        return implode("\n", [...$lines, '', '<b>Per project</b>', ...$this->topList(
            $this->view->expenseByProject(),
            fn (array $row) => $this->rupiah($row['amount']) . " ({$row['count']})",
            projects: true,
        )]);
    }

    private function advanceSection(): string
    {
        $a      = $this->view->advances();
        $unpaid = $this->combine($a['pending'], $a['approved']);

        $lines = [
            ...$this->heading('💸 <b>Advance</b>'),
            'Total: <b>' . $this->rupiah($a['total']['amount']) . "</b> ({$a['total']['count']} pengajuan)",
            'Belum dibayarkan: <b>' . $this->rupiah($unpaid['amount']) . "</b> ({$unpaid['count']})",
            'Belum dipertanggungjawabkan: <b>' . $this->rupiah($a['outstanding']['amount']) . "</b> ({$a['outstanding']['count']})",
        ];

        if ($a['owed']['count']) {
            $lines[] = '💳 Realisasi belum dibayar ke karyawan (bayar paralel): <b>' . $this->rupiah($a['owed']['amount']) . "</b> ({$a['owed']['count']})";
        }

        if ($a['overrun']['count']) {
            $lines[] = '⚠️ Melebihi dana: ' . $this->amount($a['overrun'], 'advance') . ' — menunggu persetujuan Finance';
        }

        if ($a['rejected']['count']) {
            $lines[] = '<i>Ditolak, tidak dihitung: ' . $this->rupiah($a['rejected']['amount']) . " ({$a['rejected']['count']})</i>";
        }

        return implode("\n", [...$lines, '', '<b>Per project</b>', ...$this->topList(
            $this->view->advanceByProject(),
            fn (array $row) => $this->rupiah($row['amount']) . " ({$row['count']})"
                . "\n   cair " . $this->rupiah($row['disbursed']) . ' · realisasi ' . $this->rupiah($row['realized'])
                . ($row['outstanding'] > 0 ? ' · <b>sisa ' . $this->rupiah($row['outstanding']) . '</b>' : ''),
            projects: true,
        )]);
    }

    private function receivablesSection(): string
    {
        $unpaid = $this->view->unpaidInvoices();
        $today  = Carbon::today();
        $lines  = $this->heading('⏰ <b>Belum dibayar</b>');

        if ($unpaid->isEmpty()) {
            return implode("\n", [...$lines, 'Semua invoice pada periode ini sudah dibayar. 🎉']);
        }

        $lines[] = $unpaid->count() . ' invoice · <b>' . $this->rupiah($unpaid->sum(fn ($i) => FinanceOverview::invoiceUnpaid($i))) . '</b>';
        $lines[] = '';

        foreach ($unpaid->take(self::LIST_LIMIT) as $invoice) {
            $due     = $invoice->due_date ? Carbon::parse($invoice->due_date) : null;
            $overdue = $due && $due->lt($today) ? (int) $due->diffInDays($today) : 0;

            $lines[] = ($overdue > 0 ? '🔴' : '🟡') . ' <b>' . e(ClientLabel::invoice($invoice)) . '</b>'
                . "\n   Sisa <b>" . $this->rupiah(FinanceOverview::invoiceUnpaid($invoice)) . '</b> dari ' . $this->rupiah(FinanceOverview::invoiceValue($invoice))
                . ' · ' . $this->kindLabel($invoice)
                . "\n   " . e((string) $invoice->uuid) . ' · jatuh tempo ' . ($due ? $due->locale('id')->translatedFormat('j M Y') : '-')
                . ($overdue > 0 ? " (lewat {$overdue} hari)" : '');
        }

        if ($unpaid->count() > self::LIST_LIMIT) {
            $lines[] = '…dan ' . ($unpaid->count() - self::LIST_LIMIT) . ' invoice lain (lihat file Excel).';
        }

        $lines[] = '';
        $lines[] = '<i>Ada pembayaran masuk? Ketik /bayar untuk mencatatnya.</i>';

        return implode("\n", $lines);
    }

    private function kindLabel(Invoice $invoice): string
    {
        return match (FinanceOverview::invoiceKind($invoice)) {
            'dp'    => 'DP ' . $invoice->dpPercentage() . '%',
            'final' => 'Pelunasan',
            default => 'Full payment',
        };
    }

    private function pendingSection(): string
    {
        $pending = $this->overview->pending();
        // Antrean saat ini, tidak mengikuti periode.
        $lines   = ['⏳ <b>Menunggu proses</b>', '<i>Semua yang masih menunggu, tidak mengikuti periode.</i>'];

        foreach (['advance' => '💸 Advance', 'expense' => '💰 Expense'] as $type => $label) {
            /** @var \Illuminate\Support\Collection<int, Advance|Expense> $items */
            $items = $pending[$type];

            $lines[] = '';
            $lines[] = "<b>{$label}</b> — {$items->count()} pengajuan · " . $this->rupiah($items->sum('amount'));

            foreach ($items->take(self::LIST_LIMIT) as $item) {
                $description = $type === 'advance' ? $item->keterangan_advance : $item->keterangan_expense;
                $waiting     = $item->status === 'Disetujui' ? 'perlu dibayar' : 'perlu persetujuan';

                $lines[] = '• ' . e($this->name($item->user)) . ' — ' . $this->rupiah($item->amount) . " · <i>{$waiting}</i>"
                    . "\n   " . e(Text::short($description, 60))
                    . ' · ' . $item->created_at?->locale('id')->diffForHumans();
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Daftar teratas untuk chat; selengkapnya di file Excel.
     *
     * @return array<int, string>
     */
    private function topList(\Illuminate\Support\Collection $rows, \Closure $describe, bool $projects = false): array
    {
        if ($rows->isEmpty()) {
            return ['-'];
        }

        $lines = $rows->take(self::LIST_LIMIT)
            ->map(function (array $row) use ($describe, $projects) {
                if (! $projects) {
                    return '• ' . e($row['label']) . ': ' . $describe($row);
                }

                // "PIC - Perusahaan | Project": klien tebal di baris sendiri, nama
                // project dan angkanya di bawahnya, supaya tidak terpenggal di HP.
                [$client, $name] = str_contains($row['label'], ' | ')
                    ? [Str::beforeLast($row['label'], ' | '), Str::afterLast($row['label'], ' | ')]
                    : [$row['label'], null];

                return '• <b>' . e($client) . "</b>\n   " . ($name !== null ? e($name) . ' · ' : '') . $describe($row);
            })
            ->all();

        if ($rows->count() > self::LIST_LIMIT) {
            $lines[] = '…dan ' . ($rows->count() - self::LIST_LIMIT) . ' lainnya (lihat file Excel).';
        }

        return $lines;
    }

    /**
     * Rekap struk dan invoice pembelian (nota Expense + struk Realisasi), data
     * yang sama dengan halaman Faktur → Masukan.
     */
    private function receiptRecapSection(): string
    {
        $rows  = app(FakturCollector::class)->masukan($this->view->period());
        $lines = $this->heading('🧾 <b>Rekap struk & invoice pembelian</b>');

        if ($rows->isEmpty()) {
            return implode("\n", [...$lines, 'Belum ada struk atau invoice pembelian di periode ini.']);
        }

        $group = fn (string $key) => $rows->groupBy($key)
            ->map(fn (Collection $group, string $label) => ['label' => $label, 'count' => $group->count(), 'amount' => $group->sum('amount')])
            ->sortByDesc('amount')
            ->values();
        $list = function (Collection $groups, int $limit) {
            $shown = $groups->take($limit)->map(fn (array $row) => '• ' . e(Text::short($row['label'], 60)) . ' — ' . $this->rupiah($row['amount']) . " ({$row['count']})");

            return [...$shown, ...($groups->count() > $limit ? ['• … ' . ($groups->count() - $limit) . ' lainnya'] : [])];
        };
        $source  = fn (string $name) => $rows->where('source', $name);
        $noFile  = $rows->filter(fn (array $row) => ! collect($row['files'])->contains('exists', true))->values();

        return implode("\n", [
            ...$lines,
            "{$rows->count()} dokumen · total <b>" . $this->rupiah($rows->sum('amount')) . '</b>',
            '• Expense: ' . $source('Expense')->count() . ' · ' . $this->rupiah($source('Expense')->sum('amount')),
            '• Realisasi advance: ' . $source('Realisasi')->count() . ' · ' . $this->rupiah($source('Realisasi')->sum('amount')),
            '',
            '📁 <b>Per project</b>',
            ...$list($group('project'), 8),
            '',
            '👤 <b>Per pengaju</b>',
            ...$list($group('user'), 8),
            ...($noFile->isNotEmpty() ? [
                '',
                "⚠️ <b>{$noFile->count()} tanpa file struk</b> (" . $this->rupiah($noFile->sum('amount')) . '):',
                ...$noFile->take(5)->map(fn (array $row) => '• ' . $row['date']->format('d/m') . ' · ' . e($row['user']) . ' · ' . e(Text::short($row['description'], 40)) . ' · ' . $this->rupiah($row['amount'])),
                ...($noFile->count() > 5 ? ['• … ' . ($noFile->count() - 5) . ' lainnya'] : []),
            ] : []),
            '',
            '<i>Expense dihitung dari tanggal pengajuan (tanggal struk bila dikirim lewat bot), realisasi dari tanggal laporannya. ZIP berisi semua file struk + daftar Excel-nya.</i>',
        ]);
    }

    /** Semua file struk periode ini + daftar Excel-nya, sama dengan ZIP di ERP → Faktur. */
    private function sendReceiptZip(int|string $chatId, ?User $user): void
    {
        if (! FakturCollector::visibleTo($user)) {
            $this->telegram->sendMessage($chatId, 'Unduh file struk butuh izin halaman <b>Faktur</b> (Settings → Roles).');

            return;
        }

        $period = $this->periodFor($chatId);

        if ($period->isAll()) {
            $this->telegram->sendMessage($chatId, 'Pilih periodenya dulu (📅 Periode), file struk semua waktu terlalu besar untuk Telegram.');

            return;
        }

        $this->telegram->typing($chatId);
        $label = implode('_', $period->toArray());
        $path  = app(FakturCollector::class)->zip($period, "rekap-struk-{$label}.xlsx");

        try {
            $sent = filesize($path) <= self::MAX_UPLOAD_BYTES
                && $this->telegram->sendDocument($chatId, $path, "struk-{$label}.zip", '🗂 Struk & invoice pembelian · ' . $period->label() . '. Nama file: tanggal, pengaju, keterangan, nominal.');
        } finally {
            @unlink($path);
        }

        if (! $sent) {
            $this->telegram->sendMessage($chatId, 'File struk terlalu besar atau gagal dikirim lewat Telegram. Unduh dari ERP → Finance → Faktur, atau pilih periode yang lebih pendek.');
        }
    }

    private function sendExport(int|string $chatId): void
    {
        $this->telegram->typing($chatId);

        $period = $this->periodFor($chatId);
        $path   = $this->export->toFile($period);
        $suffix = $period->isAll() ? 'semua-waktu' : implode('_', $period->toArray());

        try {
            $sent = $this->telegram->sendDocument(
                $chatId,
                $path,
                "laporan-keuangan-{$suffix}.xlsx",
                '📎 Laporan keuangan · ' . $period->label() . '. Sheet: Ringkasan, Invoice, Expense, Advance, Per Project.'
            );

            file_put_contents($path, app(ReportPdfBuilder::class)->finance($period)->output());
            $sent = $this->telegram->sendDocument($chatId, $path, "laporan-keuangan-{$suffix}.pdf", '📄 Versi PDF, siap dibaca atau diteruskan.') && $sent;
        } finally {
            @unlink($path);
        }

        if (! $sent) {
            $this->telegram->sendMessage($chatId, 'File laporan gagal dikirim. Coba lagi sebentar.');
        }
    }

    /**
     * Analisa asisten keuangan (FinanceAdvisor); $question kosong = analisa umum.
     */
    private function sendAnalysis(int|string $chatId, string $question): void
    {
        $this->telegram->typing($chatId);

        $advisor = app(FinanceAdvisor::class);

        $this->telegram->sendMessage($chatId, $advisor->message($advisor->analyze($question)));
    }

    /**
     * Teks bebas yang berupa pertanyaan ("berapa piutang yang telat?"), bukan
     * sapaan atau kata kunci: dijawab asisten keuangan, bukan ringkasan.
     */
    private static function looksLikeQuestion(string $text): bool
    {
        return count(preg_split('/\s+/u', trim($text))) >= 2
            && (str_contains($text, '?') || preg_match('/^(kenapa|mengapa|berapa|apa|apakah|bagaimana|gimana|siapa|kapan|mana|tolong|coba|bisakah|analisa|analisis)\b/iu', trim($text)));
    }

    private function forgetInputs(int|string $chatId): void
    {
        $this->approvals->forget($chatId);
        $this->payment->forget($chatId);
        Cache::forget($this->periodAwaitKey($chatId));
    }

    private function helpText(): string
    {
        return <<<'HTML'
        📊 <b>Bot laporan keuangan</b>

        <b>Laporan</b>
        /ringkasan – ringkasan invoice, expense, dan advance
        /invoice – invoice masuk per jenis dan daftarnya
        /expense – expense per kategori dan per project
        /advance – advance per project: cair, realisasi, sisa
        /piutang – invoice yang belum dibayar
        /pending – pengajuan yang menunggu diproses
        /rekap – rekap struk & invoice pembelian: per project, per pengaju, yang belum ada file struknya, dan unduh semua struk (ZIP). Bisa langsung periodenya: <code>/rekap oktober</code>
        /analisa – status keuangan, prioritas minggu ini, dan langkahnya. Bisa bertanya langsung, mis. <code>/analisa kenapa kas bulan ini minus?</code> atau ketik pertanyaannya saja

        <b>Periode &amp; file</b>
        /periode – ganti periode, mis. <code>/periode oktober 2026</code>
        /excel – unduh data periode ini dalam file Excel

        <b>Pembayaran</b>
        /bayar – catat pembayaran invoice yang masuk
        Bisa langsung mencari: <code>/bayar nama klien</code>
        /mutasi – kirim file mutasi rekening (CSV, Excel, PDF, atau foto): invoice yang dibayar dan expense/advance yang ditransfer dicocokkan, lalu dicatat sekaligus setelah kamu konfirmasi

        <b>Persetujuan &amp; verifikasi</b>
        /persetujuan – pengajuan yang menunggu disetujui/ditolak
        /verifikasi – realisasi advance yang menunggu diverifikasi: setujui kelebihan, catat pengembalian sisa, selesaikan
        Setiap pengajuan baru dan realisasi yang masuk juga dikirim ke sini, lengkap dengan tombolnya.

        <i>Periode berlaku untuk semua laporan sampai diganti.</i>
        HTML;
    }

    // =================================================================
    // Format
    // =================================================================

    private function amount(array $bucket, string $unit = 'pengajuan'): string
    {
        return '<b>' . $this->rupiah($bucket['amount']) . "</b> ({$bucket['count']} {$unit})";
    }

    private function combine(array ...$buckets): array
    {
        return [
            'count'  => array_sum(array_column($buckets, 'count')),
            'amount' => array_sum(array_column($buckets, 'amount')),
        ];
    }

    private function rupiah(int|float|string|null $amount): string
    {
        return 'Rp ' . number_format((float) $amount, 0, ',', '.');
    }

    private function name(?User $user): string
    {
        return $user ? (trim("{$user->firstname} {$user->lastname}") ?: (string) $user->username) : '-';
    }
}
