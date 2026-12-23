<?php

namespace App\Modules\Governance\Actions;

use App\Models\User;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\AppealAccess;
use App\Modules\Governance\Elections\ElectionDisputes;
use App\Modules\Governance\Models\Appeal;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\Decision;
use App\Modules\Partners\Actions\RestoreRevoked;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class Appeals
{
    public function __construct(
        private readonly AppealAccess $access,
        private readonly HeadClaims $claims,
        private readonly RestoreRevoked $partners,
        private readonly ElectionDisputes $elections,
    ) {}

    /** Batas akhir: sekian hari setelah keputusan, sampai akhir hari WIB. */
    public static function deadline(Decision $decision): CarbonImmutable
    {
        // Hasil pemilihan memakai masa sanggah pemilihannya.
        if (ElectionDisputes::is($decision)) {
            return ElectionDisputes::closesAt($decision);
        }

        return CarbonImmutable::instance($decision->decided_at)->setTimezone('Asia/Jakarta')
            ->addDays(RuleSetting::int('appeals.deadline_days'))->endOfDay()->startOfSecond();
    }

    public function submit(User $user, Decision $decision, string $reason): Appeal
    {
        abort_unless($this->access->canView($user, $decision), 404);
        abort_unless($this->access->isAffected($user, $decision), 403);

        return DB::transaction(function () use ($user, $decision, $reason) {
            if (Appeal::query()->where('decision_id', $decision->id)->exists()) {
                throw new DomainError('appeal_exists', 'Keputusan ini sudah pernah dibanding.', 409);
            }
            if (now()->greaterThan(self::deadline($decision))) {
                throw new DomainError('appeal_expired', 'Batas waktu banding sudah lewat.', 409);
            }

            $appeal = Appeal::query()->create([
                'decision_id' => $decision->id, 'appellant_user_id' => $user->id, 'reason' => $reason, 'status' => 'diajukan',
            ]);
            AuditLog::record($user, 'appeal.submitted', $appeal, $decision->organization_id);

            return $appeal;
        });
    }

    public function decide(User $reviewer, Appeal $appeal, bool $grant, string $note, ?string $restoration): Appeal
    {
        abort_unless($this->access->canView($reviewer, $appeal->decision) || $appeal->appellant_user_id === $reviewer->id, 404);

        return DB::transaction(function () use ($reviewer, $appeal, $grant, $note, $restoration) {
            $appeal = Appeal::query()->lockForUpdate()->findOrFail($appeal->id);
            $decision = $appeal->decision;
            if ($decision->decided_by === $reviewer->id || $appeal->appellant_user_id === $reviewer->id) {
                throw new DomainError('reviewer_is_decider', 'Banding harus diputus orang lain.', 403);
            }
            abort_unless($this->access->canReview($reviewer, $decision), 403);
            if (ElectionDisputes::is($decision) && $this->elections->isInterested($reviewer, $decision)) {
                throw new DomainError('reviewer_is_decider', 'Panitia dan calon tidak boleh memutus sengketa pemilihannya.', 403);
            }
            if ($appeal->status !== 'diajukan') {
                throw new DomainError('already_decided', 'Banding ini sudah diputus.', 409);
            }

            // Pemulihan yang bisa dikerjakan sistem berjalan dalam transaksi yang sama.
            if ($grant) {
                match ($decision->type) {
                    'penolakan_ketua' => $this->claims->reopen($decision, $reviewer),
                    'pencabutan_mitra' => $this->partners->handle($reviewer, $decision),
                    'hasil_pemilihan' => ElectionDisputes::is($decision) ? $this->elections->reopen($decision, $reviewer) : null,
                    default => null,
                };
            }

            $before = $appeal->attributesToArray();
            $appeal->update([
                'status' => $grant ? 'dikabulkan' : 'ditolak', 'reviewer_user_id' => $reviewer->id,
                'review_note' => $note, 'restoration' => $grant ? $restoration : null, 'decided_at' => now(),
            ]);
            AuditLog::record($reviewer, 'appeal.decided', $appeal, $decision->organization_id, $before);

            return $appeal;
        });
    }
}
