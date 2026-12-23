<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventSurplusTransfer;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Finance\Actions\Idempotent;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Finance\Models\Transfer;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Satu-satunya jalan uang keluar dari kas event ke kas umum: pemindahan berpasangan, bukan pendapatan. */
class SurplusTransfers
{
    use Idempotent;

    public function __construct(private readonly Ledger $ledger, private readonly EventMoney $money) {}

    public function handle(User $user, Event $event, string $key): EventSurplusTransfer
    {
        return DB::transaction(function () use ($user, $event, $key) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $fingerprint = $this->fingerprint(['surplus_event' => $event->id]);
            $existing = Transfer::query()->where('created_by', $user->id)->where('idempotency_key', $key)->first();
            if ($this->replay($existing, $fingerprint)) {
                return EventSurplusTransfer::query()->where('transfer_id', $existing->id)->firstOrFail();
            }

            $report = OrgReport::query()->where('event_id', $event->id)->where('status', 'terbit')->orderByDesc('version')->first()
                ?? throw new DomainError('report_not_published', 'Terbitkan laporan event dulu.', 409);
            $from = $event->cash()->first();
            $to = FinancialAccount::query()->where('organization_id', $event->organization_id)->where('type', 'umum')
                ->where('status', 'aktif')->whereNull('event_id')->first();
            if ($from === null || $to === null) {
                throw new DomainError('account_not_set', 'Kas event atau kas umum belum ada.', 409);
            }
            $this->ledger->lock($from->id, $to->id);
            if ($this->money->hasUnfinished($event)
                || Expense::query()->where('financial_account_id', $from->id)->whereIn('status', ['diajukan', 'disetujui'])->exists()
                || LedgerReversal::query()->whereIn('ledger_entry_id', $from->entries()->select('id'))->whereIn('status', ['diajukan', 'disetujui'])->exists()) {
                throw new DomainError('pending_obligations', 'Masih ada tagihan vendor, verifikasi, atau pengembalian yang belum selesai.', 409);
            }
            $hasEventMoney = $from->entries()->where(fn ($q) => $q->whereNotNull('sponsorship_id')->orWhereNotNull('registration_id'))->exists();
            $held = $this->held($event, $from->id);
            $amount = $this->ledger->balance($from) - $held;
            if (! $hasEventMoney || $amount <= 0) {
                throw new DomainError('nothing_to_transfer', 'Tidak ada sisa dana yang bisa dipindahkan.', 409);
            }

            $reason = "Sisa dana event {$event->title}";
            $transfer = Transfer::query()->create([
                'organization_id' => $event->organization_id, 'from_account_id' => $from->id, 'to_account_id' => $to->id,
                'amount' => $amount, 'reason' => mb_substr($reason, 0, 500), 'created_by' => $user->id,
                'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ]);
            $surplus = EventSurplusTransfer::query()->create([
                'event_id' => $event->id, 'transfer_id' => $transfer->id, 'report_id' => $report->id,
                'amount' => $amount, 'held_amount' => $held, 'created_by' => $user->id,
            ]);
            AuditLog::record($user, 'event.surplus_transferred', $surplus, $event->organization_id);
            foreach (['keluar' => $from->id, 'masuk' => $to->id] as $direction => $account) {
                $this->ledger->post([
                    'financial_account_id' => $account, 'entry_date' => EffectivePermissions::today(), 'direction' => $direction,
                    'amount' => $amount, 'kind' => 'transfer', 'category' => 'sisa_dana_event',
                    'description' => mb_substr($reason, 0, 500), 'transfer_id' => $transfer->id,
                ], $user);
            }

            return $surplus;
        });
    }

    /** Dana sponsor yang perjanjiannya tidak mengizinkan pemindahan tetap di kas event (keputusan 7A-9). */
    private function held(Event $event, int $accountId): int
    {
        $ids = Sponsorship::query()->where('event_id', $event->id)->where('surplus_transfer_allowed', false)->pluck('id');
        $entries = LedgerEntry::query()->where('financial_account_id', $accountId)->whereIn('sponsorship_id', $ids)->pluck('amount', 'id');

        return (int) $entries->sum() - (int) LedgerEntry::query()->whereIn('reverses_entry_id', $entries->keys())->sum('amount');
    }
}
