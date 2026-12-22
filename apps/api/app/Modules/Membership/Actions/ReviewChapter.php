<?php

namespace App\Modules\Membership\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Governance\Actions\BoardService;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Regional memeriksa, pusat memoderasi; bila berbiaya, pusat mengesahkan setelah lunas. */
class ReviewChapter
{
    use ChecksChapterName, HandlesRegistrations;

    public function __construct(
        private readonly IssueInvoice $invoices,
        private readonly BoardService $board,
        private readonly JoinChapter $joinChapter,
        private readonly TransferChapter $transferChapter,
    ) {}

    public function screen(User $actor, ChapterRegistration $registration, bool $approve, ?string $reason): ChapterRegistration
    {
        return DB::transaction(function () use ($actor, $registration, $approve, $reason) {
            $registration = $this->lock($actor, $registration, ['screening']);

            return $this->change($registration, $actor, 'chapter_registration.screened',
                ($approve ? ['status' => 'moderasi'] : ['status' => 'ditolak', 'rejection_reason' => $reason])
                + ['screened_by' => $actor->id, 'screened_at' => now()]);
        });
    }

    public function moderate(User $actor, ChapterRegistration $registration, bool $approve, ?string $reason): ChapterRegistration
    {
        return DB::transaction(function () use ($actor, $registration, $approve, $reason) {
            // Yang sudah ditagih masih bisa ditolak selama belum ada uang.
            $registration = $this->lock($actor, $registration, $approve ? ['moderasi'] : ['moderasi', 'menunggu_bayar']);
            $moderated = ['moderated_by' => $actor->id, 'moderated_at' => now()];

            if (! $approve) {
                $this->releaseInvoice($registration->invoice_id, $actor);

                return $this->change($registration, $actor, 'chapter_registration.rejected',
                    $moderated + ['status' => 'ditolak', 'rejection_reason' => $reason]);
            }

            $regional = $registration->regional;
            if (FeeSchedule::current($regional, InvoicePurpose::ChapterRegistration) === null) {
                $registration->fill($moderated);

                return $this->found($actor, $registration);
            }

            $invoice = $this->invoices->handle($regional, $registration->user, InvoicePurpose::ChapterRegistration,
                'chapter_registrations', $registration->id, "reg-chapter-{$registration->id}", actor: $actor);

            return $this->change($registration, $actor, 'chapter_registration.moderated',
                $moderated + ['status' => 'menunggu_bayar', 'invoice_id' => $invoice->id]);
        });
    }

    /** Pengesahan setelah pembayaran terverifikasi. */
    public function approve(User $actor, ChapterRegistration $registration): ChapterRegistration
    {
        return DB::transaction(function () use ($actor, $registration) {
            $registration = $this->lock($actor, $registration, ['menunggu_bayar']);
            $this->requirePaid($registration->invoice_id);

            return $this->found($actor, $registration);
        });
    }

    public function cancel(User $user, ChapterRegistration $registration): ChapterRegistration
    {
        return DB::transaction(function () use ($user, $registration) {
            $registration = ChapterRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            $this->requireOpen($registration, ChapterRegistration::OPEN);
            $this->releaseInvoice($registration->invoice_id, $user);

            return $this->change($registration, $user, 'chapter_registration.cancelled', ['status' => 'dibatalkan']);
        });
    }

    private function lock(User $actor, ChapterRegistration $registration, array $statuses): ChapterRegistration
    {
        $registration = ChapterRegistration::query()->lockForUpdate()->findOrFail($registration->id);
        $this->requireOpen($registration, $statuses);
        $this->requireNotSelf($actor, $registration->user_id);

        return $registration;
    }

    private function change(ChapterRegistration $registration, User $actor, string $action, array $changes): ChapterRegistration
    {
        $before = $registration->getOriginal();
        $registration->update($changes);
        AuditLog::record($actor, $action, $registration, $registration->regional_id, $before);

        return $registration;
    }

    /**
     * Membuat chapter, menjadikan pendaftar anggotanya, dan mengakuinya sebagai ketua periode awal.
     * Gagal satu, batal semua.
     */
    private function found(User $actor, ChapterRegistration $registration): ChapterRegistration
    {
        $regional = Organization::query()->lockForUpdate()->findOrFail($registration->regional_id);
        if (! $regional->isPubliclyVisible()) {
            throw new DomainError('regional_not_open', 'Regional tujuan tidak tersedia.');
        }
        $this->requireFreeName($regional->id, $registration->name, $registration->id);

        $chapter = Organization::query()->create([
            'type' => 'chapter', 'parent_id' => $regional->id, 'name' => $registration->name,
            'region' => $registration->region, 'status' => 'aktif',
        ]);

        $user = $this->lockUser($registration->user_id);
        $member = $user->memberProfile()->first();
        $this->requireEligibleHead($member);
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();

        if ($member === null) {
            $member = MemberProfile::query()->forceCreate([
                'user_id' => $user->id, 'full_name' => $registration->head_full_name, 'city' => $registration->head_city,
                'member_number' => $this->newMemberNumber(), 'type' => 'anggota_chapter', 'status' => 'aktif',
                'joined_at' => $today->toDateString(),
            ]);
        }
        $member->activeMembership()->exists()
            ? $this->transferChapter->handle($member, $chapter, $today)
            : $this->joinChapter->handle($member, $chapter, $today);

        $this->board->appointHead($chapter, [
            'member_number' => $member->member_number,
            'mandate_basis' => $registration->mandate_basis,
            'term' => [
                'name' => 'Periode awal', 'starts_on' => EffectivePermissions::today(),
                'ends_on' => $registration->term_ends_on->toDateString(),
            ],
        ], $actor);

        return $this->change($registration, $actor, 'chapter_registration.approved',
            ['status' => 'disetujui', 'organization_id' => $chapter->id]);
    }
}
