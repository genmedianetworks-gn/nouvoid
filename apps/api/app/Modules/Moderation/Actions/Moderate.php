<?php

namespace App\Modules\Moderation\Actions;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\Content;
use App\Modules\Community\Models\Listing;
use App\Modules\Community\Models\Post;
use App\Modules\Community\Models\Thread;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Moderation\Models\ContentReport;
use App\Modules\Moderation\Models\ContentViolation;
use App\Modules\Partners\Actions\Placements;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerReview;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Perubahan status konten, penutupan laporan, pelanggaran, dan audit selalu dalam satu transaksi. */
class Moderate
{
    public function __construct(private readonly ForumAccess $access) {}

    public function hide(User $user, Content $target, string $reason, ?string $violation = null): Content
    {
        return $this->locked($user, $target, function (Content $target) use ($user, $reason, $violation) {
            $this->applyHide($user, $target, $reason);
            $this->closeReports($user, $target::KIND, $target->id, 'ditindak', 'sembunyikan', $reason);
            $this->recordViolation($user, $target::KIND, $target->id, $target->authorUserId(), $target->author?->id, $violation, null);
        });
    }

    public function unhide(User $user, Content $target): Content
    {
        return $this->locked($user, $target, function (Content $target) use ($user) {
            if (! $target->isHidden()) {
                return;
            }
            $before = $target->attributesToArray();
            $data = ['hidden_at' => null, 'hidden_by' => null, 'hidden_reason' => null];
            if ($target instanceof Thread) {
                $data['status'] = $target->locked_at ? 'dikunci' : 'terbit';
            } elseif ($target instanceof Post) {
                $data['status'] = 'terbit';
            }
            $target->update($data);
            AuditLog::record($user, $target::KIND.'.unhidden', $target, $target->organizationId(), $before);
        });
    }

    public function lock(User $user, Thread $thread, bool $locked): Content
    {
        return $this->locked($user, $thread, fn (Thread $thread) => $this->applyLock($user, $thread, $locked));
    }

    /** @param  'sembunyikan'|'kunci'|'tindak'|'tolak'  $action */
    public function resolve(User $user, ContentReport $report, string $action, ?string $note, ?string $violation): ContentReport
    {
        return DB::transaction(function () use ($user, $report, $action, $note, $violation) {
            // Target dikunci lebih dulu, sehingga dua keputusan atas target yang sama bergiliran.
            $target = $this->target($report->target_type, $report->target_id);
            $report = ContentReport::query()->lockForUpdate()->findOrFail($report->id);
            if (! in_array($report->status, ContentReport::OPEN, true)) {
                throw new DomainError('report_already_resolved', 'Laporan ini sudah diputus.', 409);
            }

            $allowed = match ($report->target_type) {
                'user' => ['tindak', 'tolak'],
                'listing', 'ulasan' => ['sembunyikan', 'tolak'],
                'partner' => ['tindak', 'tolak'],
                default => ['sembunyikan', 'kunci', 'tolak'],
            };
            if (! in_array($action, $allowed, true)) {
                throw new DomainError('invalid_action', 'Tindakan itu tidak berlaku untuk laporan ini.');
            }

            if ($action === 'sembunyikan' && $target instanceof PartnerReview) {
                $this->hideReview($user, $target, $note ?? 'Melanggar aturan komunitas.');
            } elseif ($action === 'sembunyikan') {
                $this->applyHide($user, $target, $note ?? 'Melanggar aturan komunitas.');
            }
            if ($action === 'kunci') {
                $this->applyLock($user, $target instanceof Post ? Thread::query()->lockForUpdate()->findOrFail($target->thread_id) : $target, true);
            }
            if ($action !== 'tolak') {
                [$owner, $member] = match (true) {
                    $target instanceof Content => [$target->authorUserId(), $target->author?->id],
                    $target instanceof PartnerReview => [$target->member->user_id, $target->member_profile_id],
                    $target instanceof Partner => [$target->owner_user_id, $target->owner->memberProfile?->id],
                    default => [$target->user_id, $target->id],
                };
                $this->recordViolation($user, $report->target_type, $report->target_id, $owner, $member, $violation, $report->id);
            }
            $this->closeReports($user, $report->target_type, $report->target_id, $action === 'tolak' ? 'ditolak' : 'ditindak', $action, $note);

            return $report->refresh();
        });
    }

    public function revoke(User $user, ContentViolation $violation, string $reason): ContentViolation
    {
        return DB::transaction(function () use ($user, $violation, $reason) {
            $violation = ContentViolation::query()->lockForUpdate()->findOrFail($violation->id);
            if ($violation->revoked_at === null) {
                $before = $violation->attributesToArray();
                $violation->update(['revoked_at' => now(), 'revoked_by' => $user->id, 'revoke_reason' => $reason]);
                AuditLog::record($user, 'violation.revoked', $violation, null, $before);
            }

            return $violation;
        });
    }

    public function target(string $type, int $id): Content|MemberProfile|Partner|PartnerReview
    {
        $model = match ($type) {
            'thread' => Thread::class, 'post' => Post::class, 'listing' => Listing::class, 'user' => MemberProfile::class,
            'partner' => Partner::class, 'ulasan' => PartnerReview::class,
        };

        return $model::query()->lockForUpdate()->findOrFail($id);
    }

    private function locked(User $user, Content $target, callable $change): Content
    {
        return DB::transaction(function () use ($user, $target, $change) {
            $target = $target::query()->lockForUpdate()->findOrFail($target->id);
            $this->authorize($user, $target);
            $change($target);

            return $target->refresh();
        });
    }

    public function authorize(User $user, Content $target): void
    {
        abort_unless($this->access->canModerate($user, $target->organizationId()), 403);
        if ($target->authorUserId() === $user->id) {
            throw new DomainError('self_moderation', 'Anda tidak bisa memoderasi konten sendiri.', 403);
        }
    }

    private function hideReview(User $user, PartnerReview $review, string $reason): void
    {
        $before = $review->attributesToArray();
        $review->update(['status' => 'disembunyikan', 'hidden_at' => now(), 'hidden_by' => $user->id, 'hidden_reason' => $reason]);
        AuditLog::record($user, 'partner_review.hidden', $review, null, $before);
    }

    private function applyHide(User $user, Content $target, string $reason): void
    {
        if ($target->isHidden()) {
            return;
        }
        $before = $target->attributesToArray();
        $data = ['hidden_at' => now(), 'hidden_by' => $user->id, 'hidden_reason' => $reason];
        $target->update($target instanceof Listing ? $data : $data + ['status' => 'disembunyikan']);
        AuditLog::record($user, $target::KIND.'.hidden', $target, $target->organizationId(), $before);
    }

    private function applyLock(User $user, Thread $thread, bool $locked): void
    {
        if ($thread->isHidden()) {
            throw new DomainError('content_hidden', 'Thread ini disembunyikan.', 409);
        }
        if (($thread->status === 'dikunci') === $locked) {
            return;
        }
        $before = $thread->attributesToArray();
        $thread->update(['status' => $locked ? 'dikunci' : 'terbit', 'locked_at' => $locked ? now() : null, 'locked_by' => $locked ? $user->id : null]);
        AuditLog::record($user, $locked ? 'thread.locked' : 'thread.unlocked', $thread, $thread->organizationId(), $before);
    }

    private function closeReports(User $user, string $type, int $id, string $status, string $resolution, ?string $note): void
    {
        ContentReport::query()->where('target_type', $type)->where('target_id', $id)->whereIn('status', ContentReport::OPEN)
            ->orderBy('id')->lockForUpdate()->get()
            ->each(function (ContentReport $report) use ($user, $status, $resolution, $note) {
                $before = $report->attributesToArray();
                $report->update([
                    'status' => $status, 'resolution' => $resolution, 'resolution_note' => $note,
                    'handler_user_id' => $user->id, 'handled_at' => now(),
                ]);
                AuditLog::record($user, 'report.resolved', $report, $report->organization_id, $before);
            });
    }

    private function recordViolation(User $user, string $type, int $id, int $ownerId, ?int $memberId, ?string $category, ?int $reportId): void
    {
        if ($category === null || ContentViolation::query()->where('target_type', $type)->where('target_id', $id)->whereNull('revoked_at')->exists()) {
            return;
        }
        $violation = ContentViolation::query()->create([
            'member_profile_id' => $memberId, 'user_id' => $ownerId, 'target_type' => $type, 'target_id' => $id, 'category' => $category,
            'report_id' => $reportId, 'recorded_by' => $user->id, 'recorded_at' => now(),
        ]);
        AuditLog::record($user, 'violation.recorded', $violation);
        app(Placements::class)->violated($ownerId);
    }
}
