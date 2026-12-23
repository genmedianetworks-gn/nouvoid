<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\CloseInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Partners\Models\GuaranteeClaim;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\Models\PartnerPackage;
use App\Modules\Partners\Models\PartnerSubscription;
use App\Modules\Partners\Models\RatingDowngrade;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class Subscriptions
{
    public function __construct(
        private readonly PartnerAccess $access,
        private readonly Slots $slots,
        private readonly Billing $billing,
        private readonly CloseInvoice $invoices,
    ) {}

    /** Pendaftaran baru atau perpanjangan: berkas diperiksa dulu, tagihan terbit sesudahnya. */
    public function subscribe(User $user, Partner $partner, string $code, string $key): PartnerSubscription
    {
        return DB::transaction(function () use ($user, $partner, $code, $key) {
            $partner = $this->lockOwned($user, $partner);
            if ($previous = $this->replay($partner, $key, $code)) {
                return $previous;
            }
            $package = $this->package($code);
            $current = $partner->current();
            $this->requireNothingOpen($partner);

            if ($current !== null) {
                $window = RuleSetting::int('partners.renewal_window_days');
                if (now()->lessThan($current->ends_at->subDays($window))) {
                    throw $package->rank < $current->package->rank
                        ? new DomainError('downgrade_only_at_renewal', 'Turun paket hanya bisa saat perpanjangan.', 409)
                        : new DomainError('renewal_not_open', "Perpanjangan dibuka {$window} hari sebelum berakhir.");
                }
            }
            $this->requireAllowedByRating($partner, $package);
            $this->requireDocuments($partner);

            $renewal = $partner->subscriptions()->whereNotNull('activated_at')->exists();
            $subscription = PartnerSubscription::query()->create([
                'partner_id' => $partner->id, 'package_id' => $package->id, 'type' => $renewal ? 'perpanjangan' : 'baru',
                'price_snapshot' => $package->price, 'amount_due' => $package->price, 'previous_id' => $current?->id,
                'status' => 'pemeriksaan_berkas', 'terms_version' => RuleSetting::string('partners.terms_version'), 'idempotency_key' => $key,
            ]);
            if ($partner->status !== 'lolos') {
                $partner->update(['status' => 'screening', 'rejection_reason' => null]);
            }
            AuditLog::record($user, 'partner_subscription.requested', $subscription);

            return $subscription;
        });
    }

    /** Selisih prorata atas sisa hari; tanggal akhir tidak berubah. */
    public function quote(Partner $partner, string $code): array
    {
        $current = $partner->current() ?? throw new DomainError('no_active_subscription', 'Belum ada langganan aktif.', 409);
        $package = $this->package($code);
        if ($package->rank < $current->package->rank) {
            throw new DomainError('downgrade_only_at_renewal', 'Turun paket hanya bisa saat perpanjangan.', 409);
        }
        if ($package->rank === $current->package->rank || $package->price <= $current->price_snapshot) {
            throw new DomainError('not_an_upgrade', 'Pilih paket yang lebih tinggi.');
        }
        $day = fn ($moment) => CarbonImmutable::instance($moment)->setTimezone('Asia/Jakarta')->startOfDay();
        $total = (int) $day($current->starts_at)->diffInDays($day($current->ends_at));
        $remaining = min($total, (int) $day(now())->diffInDays($day($current->ends_at)));

        return [
            'package_code' => $package->code, 'remaining_days' => $remaining, 'total_days' => $total,
            'full_difference' => $package->price - $current->price_snapshot,
            'amount' => max(1, intdiv(($package->price - $current->price_snapshot) * $remaining, $total)),
            'ends_at' => $current->ends_at->setTimezone('Asia/Jakarta')->toIso8601String(),
        ];
    }

    public function upgrade(User $user, Partner $partner, string $code, string $key): PartnerSubscription
    {
        return DB::transaction(function () use ($user, $partner, $code, $key) {
            $partner = $this->lockOwned($user, $partner);
            if ($previous = $this->replay($partner, $key, $code)) {
                return $previous;
            }
            $quote = $this->quote($partner, $code);
            $this->requireNothingOpen($partner);
            $package = $this->package($code);
            $this->requireAllowedByRating($partner, $package);

            $subscription = PartnerSubscription::query()->create([
                'partner_id' => $partner->id, 'package_id' => $package->id, 'type' => 'upgrade',
                'price_snapshot' => $package->price, 'amount_due' => $quote['amount'], 'previous_id' => $partner->current()->id,
                'status' => 'menunggu_bayar', 'terms_version' => RuleSetting::string('partners.terms_version'), 'idempotency_key' => $key,
            ]);
            $this->reserveOrBill($subscription, $partner, $package);
            AuditLog::record($user, 'partner_subscription.upgrade_requested', $subscription);

            return $subscription->refresh();
        });
    }

    /** Divisi mitra pusat meloloskan berkas; baru setelah itu tagihan terbit. */
    public function approve(User $reviewer, Partner $partner): Partner
    {
        return DB::transaction(function () use ($reviewer, $partner) {
            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $this->access->requireStaff($reviewer, Permission::ReviewPartnerDocuments, $partner);
            $this->access->requireNotRevoked($partner);
            $pending = $partner->subscriptions()->where('status', 'pemeriksaan_berkas')->with('package')->first();
            if ($pending === null && $partner->badge_hold_at === null) {
                throw new DomainError('nothing_to_review', 'Tidak ada yang menunggu pemeriksaan.', 409);
            }
            if ($pending !== null) {
                $this->requireDocuments($partner);
            }

            $before = $partner->attributesToArray();
            $partner->update(['status' => 'lolos', 'badge_hold_at' => null, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()]);
            AuditLog::record($reviewer, 'partner.approved', $partner, null, $before);
            if ($pending !== null) {
                $this->reserveOrBill($pending, $partner, $pending->package);
            }

            return $partner->refresh();
        });
    }

    public function reject(User $reviewer, Partner $partner, string $reason): Partner
    {
        return DB::transaction(function () use ($reviewer, $partner, $reason) {
            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $this->access->requireStaff($reviewer, Permission::ReviewPartnerDocuments, $partner);
            $pending = $partner->subscriptions()->where('status', 'pemeriksaan_berkas')->first()
                ?? throw new DomainError('nothing_to_review', 'Tidak ada yang menunggu pemeriksaan.', 409);

            $before = $partner->attributesToArray();
            $pending->update(['status' => 'ditolak']);
            $partner->update([
                'status' => $partner->subscriptions()->whereNotNull('activated_at')->exists() ? 'lolos' : 'ditolak',
                'rejection_reason' => $reason, 'reviewed_by' => $reviewer->id,
            ]);
            AuditLog::record($reviewer, 'partner.rejected', $partner, null, $before);

            return $partner;
        });
    }

    /** Batal oleh pemilik selama belum ada uang masuk. */
    public function cancel(User $user, Partner $partner): void
    {
        DB::transaction(function () use ($user, $partner) {
            $open = $partner->subscriptions()->whereIn('status', PartnerSubscription::OPEN)->first();
            // Urutan kunci: invoice dulu, baru mitra, sama dengan verifikasi pembayaran.
            if ($open?->invoice_id !== null) {
                Invoice::query()->lockForUpdate()->findOrFail($open->invoice_id);
            }
            $partner = $this->lockOwned($user, $partner);
            $open = $partner->subscriptions()->whereIn('status', PartnerSubscription::OPEN)->lockForUpdate()->first()
                ?? throw new DomainError('nothing_to_cancel', 'Tidak ada pengajuan yang bisa dibatalkan.', 409);
            if ($open->invoice !== null) {
                $this->invoices->cancel($open->invoice, $user);
            }
            $open->update(['status' => 'batal']);
            if ($partner->current() === null) {
                $this->slots->drop($partner);
            }
        });
    }

    /** Dipanggil di dalam transaksi verifikasi pembayaran: aktif saat itu juga. */
    public function activate(Invoice $invoice, User $verifier): void
    {
        if ($invoice->purpose !== InvoicePurpose::PartnerSubscription || $invoice->status !== InvoiceStatus::Paid) {
            return;
        }
        $subscription = PartnerSubscription::query()->where('invoice_id', $invoice->id)->first();
        if ($subscription === null) {
            return;
        }
        $partner = Partner::query()->lockForUpdate()->findOrFail($subscription->partner_id);
        $subscription = PartnerSubscription::query()->lockForUpdate()->with('package')->findOrFail($subscription->id);
        if ($partner->status === 'dicabut' || $subscription->status !== 'menunggu_bayar') {
            throw new DomainError('subscription_not_payable', 'Pengajuan mitra ini sudah tidak berlaku. Tolak pembayarannya.', 409);
        }

        $current = $partner->current();
        $starts = CarbonImmutable::now();
        $months = $subscription->package->duration_months;

        if ($subscription->type === 'upgrade') {
            $previous = PartnerSubscription::query()->lockForUpdate()->findOrFail($subscription->previous_id);
            // Bukti masuk sebelum berakhir tetapi diperiksa sesudahnya: sisa hari yang dibayar tetap diberikan.
            $ends = $previous->ends_at->isFuture() ? $previous->ends_at
                : $starts->addSeconds((int) $subscription->created_at->diffInSeconds($previous->ends_at));
            $previous->update(['status' => 'diganti']);
        } else {
            // Perpanjangan dini menyambung dari masa lama.
            $starts = $current !== null ? CarbonImmutable::instance($current->ends_at) : $starts;
            $ends = $starts->setTimezone('Asia/Jakarta')->addMonthsNoOverflow($months)->utc();
        }

        $before = $subscription->attributesToArray();
        $subscription->update(['status' => 'aktif', 'activated_at' => now(), 'starts_at' => $starts, 'ends_at' => $ends]);
        AuditLog::record($verifier, 'partner_subscription.activated', $subscription, $invoice->organization_id, $before);

        if ($subscription->type === 'perpanjangan') {
            RatingDowngrade::query()->where('partner_id', $partner->id)->where('status', 'berlaku')->get()
                ->each->update(['status' => 'diterapkan']);
        }
        if ($subscription->package->benefits['exclusive_region'] ?? false) {
            $this->slots->occupy($partner);
        } elseif ($current === null || $subscription->type === 'upgrade') {
            $this->slots->drop($partner);
        }
    }

    /** Terjadwal: tandai yang berakhir, batalkan tagihan lewat tenggat, lepas slot. */
    public function evaluate(): void
    {
        PartnerSubscription::query()->where('status', 'aktif')->where('ends_at', '<=', now())->get()
            ->each->update(['status' => 'kedaluwarsa']);

        foreach (PartnerSubscription::query()->where('status', 'menunggu_bayar')->with('invoice')->get() as $subscription) {
            if ($subscription->invoice->due_at->isPast() && ! $subscription->invoice->hasPendingPayment()
                && $subscription->invoice->status === InvoiceStatus::Issued) {
                DB::transaction(function () use ($subscription) {
                    // Dibaca ulang di bawah kunci: verifikasi bisa selesai sejak daftar ini diambil.
                    $invoice = Invoice::query()->lockForUpdate()->findOrFail($subscription->invoice_id);
                    Partner::query()->lockForUpdate()->findOrFail($subscription->partner_id);
                    $current = PartnerSubscription::query()->lockForUpdate()->findOrFail($subscription->id);
                    if ($current->status === 'menunggu_bayar' && $invoice->status === InvoiceStatus::Issued && ! $invoice->hasPendingPayment()) {
                        $this->invoices->cancel($invoice);
                        $current->update(['status' => 'batal']);
                    }
                });
            }
        }

        DB::table('partner_slots')->where('status', '!=', 'dilepas')->select('regional_id', 'kind')->distinct()->get()
            ->each(fn ($row) => DB::transaction(fn () => $this->slots->release($row->regional_id, $row->kind)));
    }

    private function reserveOrBill(PartnerSubscription $subscription, Partner $partner, PartnerPackage $package): void
    {
        if ($package->benefits['exclusive_region'] ?? false) {
            $this->slots->reserve($subscription, $partner);
        } else {
            $this->billing->bill($subscription, $partner);
        }
    }

    private function package(string $code): PartnerPackage
    {
        return PartnerPackage::onSale()->firstWhere('code', $code)
            ?? throw new DomainError('package_unavailable', 'Paket itu tidak tersedia.');
    }

    private function lockOwned(User $user, Partner $partner): Partner
    {
        $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
        $this->access->requireOwner($user, $partner);
        $this->access->requireNotRevoked($partner);

        return $partner;
    }

    private function replay(Partner $partner, string $key, string $code): ?PartnerSubscription
    {
        $previous = $partner->subscriptions()->where('idempotency_key', $key)->with('package')->first();
        if ($previous !== null && $previous->package->code !== $code) {
            throw new DomainError('idempotency_conflict', 'Idempotency-Key sudah dipakai untuk kiriman lain.', 409);
        }

        return $previous;
    }

    private function requireNothingOpen(Partner $partner): void
    {
        if ($partner->subscriptions()->where(fn ($q) => $q->whereIn('status', PartnerSubscription::OPEN)
            ->orWhere(fn ($future) => $future->where('status', 'aktif')->where('starts_at', '>', now())))->exists()
            || GuaranteeClaim::query()->where('partner_id', $partner->id)->whereIn('status', ['diajukan', 'disetujui'])->exists()) {
            throw new DomainError('subscription_open', 'Masih ada pengajuan atau klaim yang berjalan.', 409);
        }
    }

    /** Penurunan karena rating yang sudah berlaku membatasi paket periode berikutnya. */
    private function requireAllowedByRating(Partner $partner, PartnerPackage $package): void
    {
        $downgrade = RatingDowngrade::query()->where('partner_id', $partner->id)->where('status', 'berlaku')->first();
        if ($downgrade !== null && $package->rank >= $downgrade->from_rank) {
            throw new DomainError('package_limited_by_rating', 'Karena rating, periode berikutnya harus satu tingkat lebih rendah.', 409);
        }
    }

    /** Berkas wajib, diunggah sesudah pemeriksaan sebelumnya (verifikasi ulang tiap perpanjangan). */
    private function requireDocuments(Partner $partner): void
    {
        $required = ['ktp', ...($partner->kind === 'bengkel' ? ['tampak_depan', 'area_kerja'] : ['stok'])];
        $present = PartnerDocument::query()->where('partner_id', $partner->id)->whereNull('purged_at')
            ->when($partner->reviewed_at, fn ($q, $since) => $q->where('created_at', '>', $since))
            ->pluck('type')->all();
        $missing = array_values(array_diff($required, $present));
        if ($missing !== []) {
            throw new DomainError('documents_incomplete', 'Berkas belum lengkap: '.implode(', ', $missing).'.');
        }
    }
}
