<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventCommittee;
use App\Modules\Events\Models\EventPrize;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\PrizeDraw;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Finance\Models\Expense;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\MemberProfile;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/**
 * Hadiah dan undian doorprize. Semua perubahan mengunci event lalu hadiah, sama dengan urutan check-in,
 * sehingga satu unit tidak punya dua pemenang dan satu peserta tidak menang dua kali.
 */
class PrizeDraws
{
    /** @param  array<string, mixed>  $data */
    public function save(User $user, Event $event, ?EventPrize $prize, array $data): EventPrize
    {
        return DB::transaction(function () use ($user, $event, $prize, $data) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->status === 'dibatalkan') {
                throw new DomainError('event_cancelled', 'Event ini sudah dibatalkan.', 409);
            }
            $prize = $prize === null ? new EventPrize(['event_id' => $event->id, 'created_by' => $user->id, 'status' => 'siap'])
                : EventPrize::query()->lockForUpdate()->findOrFail($prize->id);
            $before = $prize->exists ? $prize->attributesToArray() : null;
            $drawn = $prize->exists ? (int) PrizeDraw::query()->where('prize_id', $prize->id)->max('unit_no') : 0;
            $prize->fill($data);
            if ($prize->source !== 'sponsor') {
                $prize->sponsorship_id = null;
            }
            if ($prize->source !== 'panitia') {
                $prize->expense_id = null;
            }
            if ($prize->status === 'gugur' || ($drawn > 0
                && ($prize->quantity < $drawn || $prize->isDirty(['source', 'sponsorship_id', 'draw_method'])))) {
                throw new DomainError('prize_locked', 'Hadiah yang sudah diundi atau gugur tidak bisa diubah seperti itu.', 409);
            }
            if ($prize->source === 'sponsor' && ! Sponsorship::query()->where('event_id', $event->id)->where('kind', 'barang_jasa')
                ->where('status', '!=', 'batal')->whereKey($prize->sponsorship_id)->exists()) {
                throw new DomainError('invalid_sponsorship', 'Pilih sponsor barang atau jasa milik event ini.');
            }
            if ($prize->expense_id !== null && ! $this->paidFromEventCash($event, $prize->expense_id)) {
                throw new DomainError('invalid_expense', 'Pilih pengeluaran kas event yang sudah dibayar.');
            }
            $prize->save();
            $this->refreshStatus($prize);
            AuditLog::record($user, $before === null ? 'prize.created' : 'prize.updated', $prize, $event->organization_id, $before);

            return $prize->refresh();
        });
    }

    public function delete(User $user, EventPrize $prize): void
    {
        DB::transaction(function () use ($user, $prize) {
            $event = Event::query()->lockForUpdate()->findOrFail($prize->event_id);
            $prize = EventPrize::query()->lockForUpdate()->findOrFail($prize->id);
            if ($prize->draws()->exists()) {
                throw new DomainError('prize_locked', 'Hadiah yang sudah diundi tidak bisa dihapus.', 409);
            }
            AuditLog::record($user, 'prize.deleted', $prize, $event->organization_id, $prize->attributesToArray());
            $prize->delete();
        });
    }

    public function void(User $user, EventPrize $prize, string $reason): EventPrize
    {
        return DB::transaction(function () use ($user, $prize, $reason) {
            $event = Event::query()->lockForUpdate()->findOrFail($prize->event_id);
            $prize = EventPrize::query()->lockForUpdate()->findOrFail($prize->id);
            if (in_array($prize->status, ['diterima', 'gugur'], true)) {
                throw new DomainError('prize_locked', 'Hadiah ini sudah selesai.', 409);
            }
            $before = $prize->attributesToArray();
            $prize->update(['status' => 'gugur', 'void_reason' => $reason]);
            AuditLog::record($user, 'prize.voided', $prize, $event->organization_id, $before);

            return $prize;
        });
    }

    /** Dipanggil saat event dibatalkan, di dalam transaksinya. */
    public function voidAll(Event $event): void
    {
        EventPrize::query()->where('event_id', $event->id)->whereNotIn('status', ['diterima', 'gugur'])
            ->update(['status' => 'gugur', 'void_reason' => 'Event dibatalkan.', 'updated_at' => now()]);
    }

    public function draw(User $user, EventPrize $prize, ?int $unit, ?int $registrationId, string $key): PrizeDraw
    {
        return DB::transaction(function () use ($user, $prize, $unit, $registrationId, $key) {
            [$event, $prize] = $this->lock($prize->id, $prize->event_id);
            $fingerprint = hash('sha256', json_encode(['draw', $unit, $registrationId]));
            if ($existing = $this->replay($prize, $key, $fingerprint)) {
                return $existing;
            }

            return $this->perform($user, $event, $prize, $unit, $registrationId, $key, $fingerprint);
        });
    }

    public function received(User $user, PrizeDraw $draw): PrizeDraw
    {
        return DB::transaction(function () use ($user, $draw) {
            [$event, $prize] = $this->lock($draw->prize_id, $draw->event_id);
            $draw = PrizeDraw::query()->lockForUpdate()->findOrFail($draw->id);
            $this->assertUndecided($draw);
            $draw->update(['outcome' => 'diterima', 'outcome_by' => $user->id, 'outcome_at' => now()]);
            $this->refreshStatus($prize);
            AuditLog::record($user, 'prize.received', $draw, $event->organization_id);

            return $draw;
        });
    }

    /**
     * Pemenang tidak hadir: dicatat dan unit yang sama diundi ulang dalam satu transaksi.
     * Bila tidak ada lagi yang berhak, ketidakhadiran tetap tercatat dan unit menunggu.
     */
    public function redraw(User $user, PrizeDraw $draw, string $reason, ?int $registrationId, string $key): PrizeDraw
    {
        return DB::transaction(function () use ($user, $draw, $reason, $registrationId, $key) {
            [$event, $prize] = $this->lock($draw->prize_id, $draw->event_id);
            $fingerprint = hash('sha256', json_encode(['redraw', $draw->id, $registrationId]));
            if ($existing = $this->replay($prize, $key, $fingerprint)) {
                return $existing;
            }
            $draw = PrizeDraw::query()->lockForUpdate()->findOrFail($draw->id);
            $this->assertUndecided($draw);
            $this->assertDrawable($event, $prize);
            $draw->update(['outcome' => 'tidak_hadir', 'outcome_by' => $user->id, 'outcome_at' => now(), 'redraw_reason' => $reason]);
            $this->refreshStatus($prize);
            AuditLog::record($user, 'prize.absent', $draw, $event->organization_id);
            if ($this->eligible($event, $user) === []) {
                return $draw;
            }

            return $this->perform($user, $event, $prize, $draw->unit_no, $registrationId, $key, $fingerprint);
        });
    }

    /** Indeks pemenang dari seed yang tersimpan; bisa dihitung ulang oleh siapa pun yang memeriksa. */
    public static function pick(string $seed, int $prize, int $unit, int $attempt, int $count): int
    {
        $limit = intdiv(1 << 52, $count) * $count;
        // Penolakan sampel: semua peserta berpeluang persis sama.
        for ($round = 0; ; $round++) {
            $value = (int) hexdec(substr(hash_hmac('sha256', "{$prize}:{$unit}:{$attempt}:{$round}", $seed), 0, 13));
            if ($value < $limit) {
                return $value % $count;
            }
        }
    }

    /**
     * Peserta yang sudah check-in, tanpa yang pernah tidak hadir saat dipanggil, yang sudah memegang hadiah,
     * panitia, dan pengundi.
     *
     * @return list<int>
     */
    public function eligible(Event $event, User $drawer): array
    {
        $members = EventCommittee::query()->where('event_id', $event->id)->whereNull('removed_at')->pluck('member_profile_id')
            ->push($drawer->memberProfile?->id)->filter()->unique()->values();
        // Tiket atas nama bebas: yang dibeli panitia atau pengundi ikut dikeluarkan.
        $accounts = MemberProfile::query()->whereIn('id', $members)->pluck('user_id')->push($drawer->id)->filter()->unique()->values();

        return EventRegistration::query()->where('event_id', $event->id)->where('status', 'hadir')->whereNotNull('checked_in_at')
            ->where(fn ($q) => $q->whereNull('member_profile_id')->orWhereNotIn('member_profile_id', $members))
            ->where(fn ($q) => $q->whereNull('buyer_user_id')->orWhereNotIn('buyer_user_id', $accounts))
            ->whereNotIn('id', PrizeDraw::query()->where('event_id', $event->id)->select('winner_registration_id'))
            ->orderBy('id')->pluck('id')->all();
    }

    private function perform(User $user, Event $event, EventPrize $prize, ?int $unit, ?int $registrationId, string $key, string $fingerprint): PrizeDraw
    {
        $this->assertDrawable($event, $prize);
        if (($prize->draw_method === 'manual') !== ($registrationId !== null)) {
            throw new DomainError('method_mismatch', $prize->draw_method === 'manual'
                ? 'Hadiah ini dicatat manual: pilih pemenangnya.' : 'Hadiah ini diundi aplikasi.');
        }
        $held = PrizeDraw::query()->where('prize_id', $prize->id)->where('outcome', '!=', 'tidak_hadir')->pluck('unit_no');
        $free = collect(range(1, $prize->quantity))->diff($held);
        if ($free->isEmpty()) {
            throw new DomainError('prize_exhausted', 'Semua unit hadiah ini sudah punya pemenang.', 409);
        }
        if ($unit !== null && ! $free->contains($unit)) {
            throw new DomainError('unit_already_drawn', 'Unit ini sudah punya pemenang atau tidak ada.', 409);
        }
        $unit ??= $free->first();

        $eligible = $this->eligible($event, $user);
        if ($eligible === []) {
            throw new DomainError('no_eligible_participant', 'Belum ada peserta check-in yang berhak.', 409);
        }
        $attempt = 1 + (int) PrizeDraw::query()->where('prize_id', $prize->id)->where('unit_no', $unit)->max('attempt');
        $seed = null;
        if ($registrationId !== null) {
            if (! in_array($registrationId, $eligible, true)) {
                throw new DomainError('not_eligible', 'Peserta ini tidak berhak diundi.');
            }
            $winner = $registrationId;
        } else {
            $seed = bin2hex(random_bytes(32));
            $winner = $eligible[self::pick($seed, $prize->id, $unit, $attempt, count($eligible))];
        }

        $draw = PrizeDraw::query()->create([
            'prize_id' => $prize->id, 'event_id' => $event->id, 'unit_no' => $unit, 'attempt' => $attempt,
            'method' => $prize->draw_method, 'drawn_by' => $user->id, 'drawn_at' => now(), 'eligible_ids' => $eligible,
            'eligible_count' => count($eligible), 'seed' => $seed, 'winner_registration_id' => $winner,
            'outcome' => 'menunggu', 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
        ]);
        $this->refreshStatus($prize);
        // Log hanya menyimpan id, tidak nama.
        AuditLog::record($user, 'prize.drawn', $draw, $event->organization_id);
        $draw->wasRecentlyCreated = true;

        return $draw;
    }

    /** @return array{0: Event, 1: EventPrize} */
    private function lock(int $prizeId, int $eventId): array
    {
        $event = Event::query()->lockForUpdate()->findOrFail($eventId);

        return [$event, EventPrize::query()->lockForUpdate()->findOrFail($prizeId)];
    }

    private function replay(EventPrize $prize, string $key, string $fingerprint): ?PrizeDraw
    {
        $existing = PrizeDraw::query()->where('prize_id', $prize->id)->where('idempotency_key', $key)->first();
        if ($existing !== null && $existing->request_fingerprint !== $fingerprint) {
            throw new DomainError('idempotency_conflict', 'Kunci ini sudah dipakai untuk kiriman lain.', 409);
        }

        return $existing;
    }

    private function assertUndecided(PrizeDraw $draw): void
    {
        if ($draw->outcome !== 'menunggu') {
            throw new DomainError('already_decided', 'Undian ini sudah diputuskan.', 409);
        }
    }

    private function assertDrawable(Event $event, EventPrize $prize): void
    {
        if ($event->status !== 'berjalan' || $prize->status === 'gugur') {
            throw new DomainError('not_drawable', 'Undian hanya saat event berjalan dan hadiahnya tidak gugur.', 409);
        }
    }

    private function refreshStatus(EventPrize $prize): void
    {
        if ($prize->status === 'gugur') {
            return;
        }
        $held = PrizeDraw::query()->where('prize_id', $prize->id)->where('outcome', '!=', 'tidak_hadir')->pluck('outcome');
        $status = match (true) {
            $held->count() < $prize->quantity => 'siap',
            $held->every(fn (string $outcome) => $outcome === 'diterima') => 'diterima',
            default => 'sudah_diundi',
        };
        $prize->update(['status' => $status]);
    }

    private function paidFromEventCash(Event $event, int $expenseId): bool
    {
        $account = $event->cash()->value('id');

        return $account !== null && Expense::query()->whereKey($expenseId)->where('financial_account_id', $account)
            ->whereIn('status', ['dibayar', 'tercatat'])->exists();
    }
}
