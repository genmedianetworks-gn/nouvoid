<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Community\Models\Listing;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Partners\Models\GuaranteeClaim;
use App\Modules\Partners\Models\Inquiry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerPackage;
use App\Modules\Partners\Models\PartnerSubscription;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Garansi awal: turun ke Terverifikasi, selisih dikembalikan sebagai entri pembalik. */
class Guarantee
{
    public function __construct(private readonly PartnerAccess $access, private readonly Slots $slots, private readonly Ledger $ledger) {}

    public function claim(User $user, Partner $partner): GuaranteeClaim
    {
        return DB::transaction(function () use ($user, $partner) {
            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $this->access->requireOwner($user, $partner);
            $this->access->requireNotRevoked($partner);
            $figures = $this->figures($partner);

            try {
                $claim = GuaranteeClaim::query()->create(['partner_id' => $partner->id] + $figures);
            } catch (UniqueConstraintViolationException) {
                throw new DomainError('guarantee_not_eligible', 'Garansi awal hanya bisa diklaim sekali.', 409);
            }
            AuditLog::record($user, 'partner_guarantee.claimed', $claim);

            return $claim->refresh();
        });
    }

    public function decide(User $reviewer, GuaranteeClaim $claim, bool $approve, ?string $reason): GuaranteeClaim
    {
        $this->access->requireStaff($reviewer, Permission::ReviewPartnerDocuments, $claim->partner);

        return DB::transaction(function () use ($reviewer, $claim, $approve, $reason) {
            $claim = GuaranteeClaim::query()->lockForUpdate()->findOrFail($claim->id);
            if ($claim->status !== 'diajukan') {
                throw new DomainError('already_decided', 'Klaim ini sudah diputus.', 409);
            }
            $before = $claim->attributesToArray();
            $claim->update([
                'status' => $approve ? 'disetujui' : 'ditolak', 'reviewed_by' => $reviewer->id,
                'rejection_reason' => $approve ? null : $reason,
            ]);
            AuditLog::record($reviewer, 'partner_guarantee.decided', $claim, null, $before);

            return $claim;
        });
    }

    /** Bendahara pusat mencatat pengembalian setelah mentransfer. */
    public function recordRefund(User $treasurer, GuaranteeClaim $claim, string $bankReference, string $transferredOn): GuaranteeClaim
    {
        abort_unless($this->access->hasNational($treasurer, Permission::VerifyPayments), 403);
        if ($claim->partner->owner_user_id === $treasurer->id) {
            throw new DomainError('self_verification', 'Pengembalian usaha sendiri harus dicatat orang lain.', 403);
        }

        return DB::transaction(function () use ($treasurer, $claim, $bankReference, $transferredOn) {
            // Urutan kunci sama dengan verifikasi pembayaran: akun kas dulu, baru mitra.
            $accounts = $this->paymentEntries($claim->partner)->pluck('financial_account_id')->unique()->values()->all();
            if ($accounts !== []) {
                $this->ledger->lock(...$accounts);
            }
            $partner = Partner::query()->lockForUpdate()->findOrFail($claim->partner_id);
            $claim = GuaranteeClaim::query()->lockForUpdate()->findOrFail($claim->id);
            if ($claim->status !== 'disetujui') {
                throw new DomainError('not_approved', 'Klaim ini tidak sedang menunggu pengembalian.', 409);
            }
            $subscription = PartnerSubscription::query()->lockForUpdate()->findOrFail($claim->subscription_id);

            $this->reverse($treasurer, $partner, $claim, $transferredOn);
            $before = $claim->attributesToArray();
            $claim->update([
                'status' => 'dikembalikan', 'recorded_by' => $treasurer->id, 'bank_reference' => $bankReference, 'transferred_on' => $transferredOn,
            ]);
            AuditLog::record($treasurer, 'partner_guarantee.refunded', $claim, null, $before);
            $this->downgrade($treasurer, $partner, $subscription);

            return $claim;
        });
    }

    public function figures(Partner $partner): array
    {
        $current = $partner->current();
        $refuse = fn (string $message) => throw new DomainError('guarantee_not_eligible', $message, 409);
        if ($current === null || ! ($current->package->benefits['guarantee'] ?? false)) {
            $refuse('Garansi awal hanya untuk paket PRO ke atas yang aktif.');
        }

        if ($partner->subscriptions()->whereIn('status', PartnerSubscription::OPEN)->exists()) {
            $refuse('Selesaikan atau batalkan pengajuan yang berjalan dulu.');
        }

        $quiet = RuleSetting::int('partners.guarantee.quiet_days');
        $first = CarbonImmutable::parse($partner->subscriptions()->whereNotNull('activated_at')->min('activated_at'))->setTimezone('Asia/Jakarta')->startOfDay();
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $elapsed = (int) $first->diffInDays($today);
        if ($elapsed < $quiet || $elapsed >= RuleSetting::int('partners.guarantee.claim_until_day')) {
            $refuse('Klaim hanya bisa pada hari ke-31 sampai ke-60 sejak aktivasi pertama.');
        }

        $clicks = DB::table('partner_events')->where('partner_id', $partner->id)->where('type', 'klik_wa')->where('valid', true)
            ->where('occurred_on', '>=', $first->toDateString())->where('occurred_on', '<', $first->addDays($quiet)->toDateString())->count();
        if ($clicks > 0) {
            $refuse('Ada klik WhatsApp sah dalam 30 hari pertama.');
        }
        if (! $partner->address || ! $partner->maps_url || ! $partner->hours || ! $partner->services) {
            $refuse('Lengkapi profil usaha dulu: peta, jam buka, dan layanan.');
        }
        if ($partner->kind === 'toko' && ! Listing::query()->onSale()->where('partner_id', $partner->id)->exists()) {
            $refuse('Toko harus punya listing aktif.');
        }
        if (Inquiry::query()->where('partner_id', $partner->id)->whereNull('first_reply_at')->exists()) {
            $refuse('Masih ada pesan anggota yang belum dibalas.');
        }

        $base = PartnerPackage::onSale()->sortBy('rank')->first();
        $total = (int) CarbonImmutable::instance($current->starts_at)->setTimezone('Asia/Jakarta')->startOfDay()
            ->diffInDays(CarbonImmutable::instance($current->ends_at)->setTimezone('Asia/Jakarta')->startOfDay());
        $remaining = min($total, (int) $today->diffInDays(CarbonImmutable::instance($current->ends_at)->setTimezone('Asia/Jakarta')->startOfDay()));
        $used = (int) DB::table('partner_benefit_usage')->where('partner_id', $partner->id)->where('used_on', '>=', $first->toDateString())->sum('value');
        $paid = (int) LedgerEntry::query()->whereIn('id', $this->paymentEntries($partner)->pluck('id'))->sum('amount');
        $refund = min($paid, max(0, intdiv(max(0, $current->price_snapshot - $base->price) * $remaining, max(1, $total)) - $used));
        if ($refund === 0) {
            $refuse('Tidak ada selisih yang bisa dikembalikan.');
        }

        return [
            'subscription_id' => $current->id, 'valid_clicks' => 0, 'used_value' => $used, 'refund_amount' => $refund,
            'formula' => ['version' => 1, 'price_paid' => $current->price_snapshot, 'base_price' => $base->price,
                'remaining_days' => $remaining, 'total_days' => $total],
        ];
    }

    /** Entri pembayaran langganan mitra ini yang belum dibalik, terbaru dulu. */
    private function paymentEntries(Partner $partner)
    {
        $invoiceIds = $partner->subscriptions()->whereNotNull('invoice_id')->pluck('invoice_id');

        return LedgerEntry::query()->where('kind', 'pembayaran')
            ->whereIn('payment_id', DB::table('payments')->whereIn('invoice_id', $invoiceIds)->select('id'))
            ->whereNotIn('id', LedgerEntry::query()->whereNotNull('reverses_entry_id')->select('reverses_entry_id'))
            ->orderByDesc('id')->get();
    }

    private function reverse(User $treasurer, Partner $partner, GuaranteeClaim $claim, string $transferredOn): void
    {
        $left = $claim->refund_amount;
        $entries = $this->paymentEntries($partner);
        $this->ledger->lock(...$entries->pluck('financial_account_id')->all());

        foreach ($entries as $entry) {
            if ($left === 0) {
                break;
            }
            $amount = min($left, $entry->amount);
            $this->ledger->post([
                'financial_account_id' => $entry->financial_account_id, 'entry_date' => $transferredOn, 'direction' => 'keluar',
                'amount' => $amount, 'kind' => 'pembalik', 'category' => $entry->category,
                'description' => "Pengembalian garansi mitra, klaim #{$claim->id}", 'reverses_entry_id' => $entry->id,
                'reason' => 'Garansi awal mitra.', 'restricted' => $entry->restricted, 'guarantee_claim_id' => $claim->id,
            ], $treasurer);
            $left -= $amount;
        }
        if ($left > 0) {
            throw new DomainError('refund_exceeds_payments', 'Pengembalian melebihi pembayaran yang tercatat.', 409);
        }
    }

    private function downgrade(User $actor, Partner $partner, PartnerSubscription $subscription): void
    {
        if ($subscription->status !== 'aktif' || $partner->status === 'dicabut') {
            return;
        }
        $base = PartnerPackage::onSale()->sortBy('rank')->first();
        $subscription->update(['status' => 'diganti']);
        PartnerSubscription::query()->create([
            'partner_id' => $partner->id, 'package_id' => $base->id, 'type' => 'garansi', 'price_snapshot' => $base->price,
            'amount_due' => 0, 'previous_id' => $subscription->id, 'status' => 'aktif', 'activated_at' => now(),
            'starts_at' => now(), 'ends_at' => $subscription->ends_at, 'terms_version' => $subscription->terms_version,
            'idempotency_key' => "garansi-{$subscription->id}",
        ]);
        $this->slots->drop($partner);
        AuditLog::record($actor, 'partner_subscription.downgraded_by_guarantee', $subscription);
    }
}
