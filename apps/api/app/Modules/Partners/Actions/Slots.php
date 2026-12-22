<?php

namespace App\Modules\Partners\Actions;

use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerSlot;
use App\Modules\Partners\Models\PartnerSubscription;

/**
 * Kuota eksklusif: satu pemegang per regional per partisi. Setiap perubahan mengunci baris regional,
 * dan indeks unik di database menjadi penjaga terakhir. Semua method dipanggil di dalam transaksi.
 */
class Slots
{
    public function __construct(private readonly Billing $billing) {}

    /** Tahan slot lalu tagih; bila penuh, masuk antrean tanpa tagihan. */
    public function reserve(PartnerSubscription $subscription, Partner $partner): void
    {
        $this->lock($partner->regional_id);
        $this->release($partner->regional_id, $partner->kind);

        $slot = PartnerSlot::query()->where('partner_id', $partner->id)->where('status', '!=', 'dilepas')->first();
        $holder = $this->holder($partner->regional_id, $partner->kind);

        if ($holder === null || $holder->partner_id === $partner->id) {
            if ($slot === null) {
                PartnerSlot::query()->create([
                    'regional_id' => $partner->regional_id, 'kind' => $partner->kind, 'partner_id' => $partner->id,
                    'status' => 'ditahan', 'queued_at' => now(),
                ]);
            } elseif ($slot->status === 'antre') {
                $slot->update(['status' => 'ditahan']);
            }
            $this->billing->bill($subscription, $partner);

            return;
        }

        if ($slot === null) {
            PartnerSlot::query()->create([
                'regional_id' => $partner->regional_id, 'kind' => $partner->kind, 'partner_id' => $partner->id,
                'status' => 'antre', 'queued_at' => now(),
            ]);
        }
        $subscription->update(['status' => 'antre_slot']);
    }

    public function occupy(Partner $partner): void
    {
        PartnerSlot::query()->where('partner_id', $partner->id)->where('status', 'ditahan')->update(['status' => 'terisi', 'updated_at' => now()]);
    }

    /** Lepas slot atau antrean milik mitra, lalu tawarkan ke antrean terdepan. */
    public function drop(Partner $partner): void
    {
        $this->lock($partner->regional_id);
        $this->free(PartnerSlot::query()->where('partner_id', $partner->id)->where('status', '!=', 'dilepas')->get());
        $this->promote($partner->regional_id, $partner->kind);
    }

    /** Pemegang yang tidak lagi berhak (berakhir tanpa memperpanjang) dilepas. */
    public function release(int $regionalId, string $kind): void
    {
        $this->lock($regionalId);
        $holder = $this->holder($regionalId, $kind);
        if ($holder !== null && ! $this->entitled($holder->partner_id)) {
            $this->free(collect([$holder]));
        }
        $this->promote($regionalId, $kind);
    }

    private function promote(int $regionalId, string $kind): void
    {
        if ($this->holder($regionalId, $kind) !== null) {
            return;
        }
        $queued = PartnerSlot::query()->where('regional_id', $regionalId)->where('kind', $kind)->where('status', 'antre')
            ->orderBy('queued_at')->orderBy('id')->get();

        foreach ($queued as $slot) {
            $subscription = PartnerSubscription::query()->where('partner_id', $slot->partner_id)->where('status', 'antre_slot')->lockForUpdate()->first();
            if ($subscription === null) {
                $this->free(collect([$slot]));

                continue;
            }
            $slot->update(['status' => 'ditahan']);
            $this->billing->bill($subscription, Partner::query()->findOrFail($slot->partner_id));
            AuditLog::record(null, 'partner_slot.offered', $slot);

            return;
        }
    }

    /** Masih berhak: langganan eksklusif berjalan, atau permintaan yang dibuat sebelum langganan lama berakhir. */
    private function entitled(int $partnerId): bool
    {
        $subscriptions = PartnerSubscription::query()->where('partner_id', $partnerId)->with('package')->orderByDesc('id')->get()
            ->filter(fn (PartnerSubscription $s) => $s->package->benefits['exclusive_region'] ?? false);

        if ($subscriptions->contains(fn (PartnerSubscription $s) => $s->status === 'aktif' && $s->ends_at->isFuture())) {
            return true;
        }
        $ended = $subscriptions->whereIn('status', ['aktif', 'kedaluwarsa'])->max('ends_at');

        return $subscriptions->contains(fn (PartnerSubscription $s) => in_array($s->status, ['pemeriksaan_berkas', 'menunggu_bayar'], true)
            && ($ended === null || $s->created_at <= $ended));
    }

    private function holder(int $regionalId, string $kind): ?PartnerSlot
    {
        return PartnerSlot::query()->where('regional_id', $regionalId)->where('kind', $kind)->whereIn('status', ['ditahan', 'terisi'])->first();
    }

    private function free(iterable $slots): void
    {
        foreach ($slots as $slot) {
            $slot->update(['status' => 'dilepas', 'released_at' => now()]);
        }
    }

    private function lock(int $regionalId): void
    {
        Organization::query()->lockForUpdate()->findOrFail($regionalId);
    }
}
