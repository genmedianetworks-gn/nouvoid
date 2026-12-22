<?php

namespace App\Modules\Membership\Actions;

use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\MemberRegistration;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReviewMember
{
    use HandlesRegistrations;

    public function __construct(private readonly JoinChapter $joinChapter, private readonly RecordPrivater $recordPrivater) {}

    /** Profil, nomor anggota, dan keanggotaan dibuat dalam satu transaksi. */
    public function approve(User $actor, MemberRegistration $registration): MemberRegistration
    {
        return DB::transaction(function () use ($actor, $registration) {
            $registration = $this->lock($registration);
            $this->requireNotSelf($actor, $registration->user_id);
            $invoice = $this->requirePaid($registration->invoice_id);

            $user = $this->lockUser($registration->user_id);
            if ($user->memberProfile()->exists()) {
                throw new DomainError('already_member', 'Akun ini sudah tercatat sebagai anggota.', 409);
            }

            $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
            $member = MemberProfile::query()->forceCreate([
                'user_id' => $user->id, 'full_name' => $registration->full_name, 'city' => $registration->city,
                'member_number' => $this->newMemberNumber(), 'type' => $registration->type, 'status' => 'aktif',
                'joined_at' => $today->toDateString(),
            ]);

            if ($registration->type === MemberType::Privater) {
                $this->recordPrivater->handle($member, $today)
                    ->update(['paid_until' => $this->paidUntil($today, $registration->periods, $invoice)]);
            } else {
                $this->joinChapter->handle($member, $registration->organization, $today);
            }

            return $this->finish($registration, $actor, 'member_registration.approved', [
                'status' => 'disetujui', 'member_profile_id' => $member->id,
            ]);
        });
    }

    public function reject(User $actor, MemberRegistration $registration, string $reason): MemberRegistration
    {
        return DB::transaction(function () use ($actor, $registration, $reason) {
            $registration = $this->lock($registration);
            $this->requireNotSelf($actor, $registration->user_id);
            $this->releaseInvoice($registration->invoice_id, $actor);

            return $this->finish($registration, $actor, 'member_registration.rejected', [
                'status' => 'ditolak', 'rejection_reason' => $reason,
            ]);
        });
    }

    /** Hanya oleh pendaftar sendiri. */
    public function cancel(User $user, MemberRegistration $registration): MemberRegistration
    {
        return DB::transaction(function () use ($user, $registration) {
            $registration = $this->lock($registration);
            $this->releaseInvoice($registration->invoice_id, $user);

            $before = $registration->attributesToArray();
            $registration->update(['status' => 'dibatalkan']);
            AuditLog::record($user, 'member_registration.cancelled', $registration, $registration->organization_id, $before);

            return $registration;
        });
    }

    private function lock(MemberRegistration $registration): MemberRegistration
    {
        $registration = MemberRegistration::query()->lockForUpdate()->findOrFail($registration->id);
        $this->requireOpen($registration, MemberRegistration::OPEN);

        return $registration;
    }

    private function finish(MemberRegistration $registration, User $actor, string $action, array $changes): MemberRegistration
    {
        $before = $registration->attributesToArray();
        $registration->update($changes + ['reviewed_by' => $actor->id, 'reviewed_at' => now()]);
        AuditLog::record($actor, $action, $registration, $registration->organization_id, $before);

        return $registration;
    }

    /** Hari terakhir yang tercakup. Bulan yang lebih pendek berakhir di hari terakhirnya. */
    private function paidUntil(CarbonImmutable $start, int $periods, Invoice $invoice): string
    {
        $unit = DB::table('fee_schedules')->where('id', $invoice->fee_schedule_id)->value('period_unit');
        $end = $start->addMonthsNoOverflow($periods * ($unit === 'tahun' ? 12 : 1));

        return ($end->day === $start->day ? $end->subDay() : $end)->toDateString();
    }
}
