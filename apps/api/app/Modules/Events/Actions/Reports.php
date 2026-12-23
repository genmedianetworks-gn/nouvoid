<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPrize;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Events\ReportBuilder;
use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Finance\Models\Votable;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class Reports
{
    private const PENDING = ['diajukan', 'disetujui'];

    public function __construct(
        private readonly ReportBuilder $builder,
        private readonly Ledger $ledger,
        private readonly ApprovalVoting $voting,
    ) {}

    /** Draf baru, atau draf yang sudah ada. Sesudah ada laporan terbit, draf adalah revisinya. */
    public function draft(User $user, Event $event, ?string $reason): OrgReport
    {
        return DB::transaction(function () use ($user, $event, $reason) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->assertReportable($event);
            $existing = OrgReport::query()->where('event_id', $event->id)->where('status', 'draf')->first();
            if ($existing !== null) {
                return $existing;
            }
            $version = (int) OrgReport::query()->where('event_id', $event->id)->max('version') + 1;
            if ($version > 1 && blank($reason)) {
                throw new DomainError('revision_reason_required', 'Tulis alasan revisi.');
            }
            $report = OrgReport::query()->create([
                'organization_id' => $event->organization_id, 'event_id' => $event->id, 'version' => $version,
                'revision_reason' => $version > 1 ? $reason : null, 'composed_by' => $user->id,
            ]);
            AuditLog::record($user, 'report.drafted', $report, $event->organization_id);

            return $report->refresh();
        });
    }

    /** Angka dihitung ulang di sini lalu dibekukan bersama perubahan status event. */
    public function publish(User $user, OrgReport $report): OrgReport
    {
        // Tenggat voting diputuskan dulu, di luar transaksi penerbitan.
        foreach ($this->pending($report->event) as $request) {
            $this->voting->resolve($request);
        }

        return DB::transaction(function () use ($user, $report) {
            $event = Event::query()->lockForUpdate()->findOrFail($report->event_id);
            $report = OrgReport::query()->lockForUpdate()->findOrFail($report->id);
            if ($report->status === 'terbit') {
                throw new DomainError('report_published', 'Laporan ini sudah terbit. Buat revisi.', 409);
            }
            $this->assertReportable($event);
            if ($account = $event->cash()->first()) {
                $this->ledger->lock($account->id);
            }
            if ($this->pending($event) !== [] || app(EventMoney::class)->hasUnfinished($event)) {
                throw new DomainError('report_has_pending_items', 'Masih ada pengeluaran atau pembalikan yang belum selesai.', 409);
            }

            $this->assertPrizesSettled($event);

            $snapshot = $this->builder->build($event);
            $before = $report->attributesToArray();
            $report->update($snapshot['summary'] + [
                'snapshot' => $snapshot, 'status' => 'terbit', 'published_by' => $user->id, 'published_at' => now(),
                'period_start' => min($event->starts_at->setTimezone('Asia/Jakarta')->toDateString(), EffectivePermissions::today()),
                'period_end' => EffectivePermissions::today(),
            ]);
            AuditLog::record($user, 'report.published', $report, $event->organization_id, $before);

            // Event batal tetap terbaca batal.
            if ($event->status === 'selesai') {
                $event->update(['status' => 'dilaporkan']);
                AuditLog::record($user, 'event.dilaporkan', $event, $event->organization_id);
            }

            return $report;
        });
    }

    /** Pemenang harus sudah diputuskan dan hadiah yang dibeli panitia sudah tercatat sebagai pengeluaran. */
    private function assertPrizesSettled(Event $event): void
    {
        $open = EventPrize::query()->where('event_id', $event->id)->where('status', '!=', 'gugur')
            ->where(fn ($q) => $q->where('status', '!=', 'diterima')->orWhere(fn ($b) => $b->where('source', 'panitia')->whereNull('expense_id')))
            ->exists();
        if ($open) {
            throw new DomainError('report_has_pending_items', 'Masih ada doorprize yang belum selesai atau belum tercatat pengeluarannya.', 409);
        }
    }

    private function assertReportable(Event $event): void
    {
        if (! in_array($event->status, ['selesai', 'dibatalkan', 'dilaporkan'], true)) {
            throw new DomainError('report_not_allowed', 'Laporan baru bisa dibuat setelah event selesai atau dibatalkan.', 409);
        }
    }

    /** @return list<Votable> */
    private function pending(Event $event): array
    {
        $account = $event->cash()->first();
        if ($account === null) {
            return [];
        }

        return [
            ...Expense::query()->where('financial_account_id', $account->id)->whereIn('status', self::PENDING)->get()->all(),
            ...LedgerReversal::query()->whereIn('ledger_entry_id', $account->entries()->select('id'))
                ->whereIn('status', self::PENDING)->get()->all(),
        ];
    }
}
