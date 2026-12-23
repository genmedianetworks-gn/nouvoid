<?php

namespace App\Modules\Membership\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\Idempotent;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberRegistration;
use App\Modules\Organization\Models\Organization;
use App\Support\BillingGate;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class ApplyMember
{
    use HandlesRegistrations, Idempotent, RecordsMembership;

    /** Jumlah periode yang boleh dibayar di muka untuk tarif bulanan. */
    public const MONTHLY_PERIODS = [1, 3, 6, 12];

    public function __construct(private readonly IssueInvoice $invoices) {}

    /** @param  array{type: string, chapter_id?: ?int, periods?: ?int, full_name: string, city: string, adart_version: string}  $data */
    public function handle(User $user, array $data, string $key): MemberRegistration
    {
        $type = MemberType::from($data['type']);
        $periods = $type === MemberType::Privater ? (int) $data['periods'] : null;
        $fingerprint = $this->fingerprint([
            'type' => $type->value, 'chapter_id' => (int) ($data['chapter_id'] ?? 0), 'periods' => $periods,
            'full_name' => $data['full_name'], 'city' => $data['city'],
        ]);

        return DB::transaction(function () use ($user, $data, $key, $type, $periods, $fingerprint) {
            $user = $this->lockUser($user->id);
            $existing = MemberRegistration::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
            if ($replay = $this->replay($existing, $fingerprint)) {
                return $replay;
            }

            // Tarif kosong berarti gratis, jadi gerbang diperiksa sebelum tarif dibaca.
            BillingGate::assertOpen();
            if ($user->memberProfile()->exists()) {
                throw new DomainError('already_member', 'Akun ini sudah tercatat sebagai anggota.', 409);
            }
            $this->requireNoOpenRegistration($user);
            $this->requireCurrentAdart($data['adart_version']);

            if ($type === MemberType::Privater) {
                $organization = Organization::national();
            } else {
                $organization = Organization::query()->find($data['chapter_id'])
                    ?? throw new DomainError('not_a_chapter', 'Organisasi tujuan bukan chapter.');
                $this->requireOpenChapter($organization);
            }

            $schedule = FeeSchedule::current($organization, InvoicePurpose::MemberRegistration);
            if ($type === MemberType::Privater) {
                if ($schedule === null || $schedule->period_unit === 'sekali') {
                    throw new DomainError('fee_not_set', 'Tarif privater belum diatur.');
                }
                if ($schedule->period_unit === 'tahun' && $periods !== 1) {
                    throw new DomainError('invalid_periods', 'Tarif tahunan hanya bisa dibayar satu periode.');
                }
            }

            $registration = MemberRegistration::query()->create([
                'user_id' => $user->id, 'type' => $type, 'organization_id' => $organization->id,
                'organization_type' => $organization->type->value, 'full_name' => $data['full_name'], 'city' => $data['city'],
                'periods' => $periods, 'status' => 'diajukan', 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ]);
            $this->acceptAdart($user, 'registrasi_member', $registration->id);

            // Chapter tanpa tarif aktif berarti tanpa biaya.
            if ($schedule !== null) {
                $invoice = $this->invoices->handle($organization, $user, InvoicePurpose::MemberRegistration,
                    'member_registrations', $registration->id, "reg-member-{$registration->id}", actor: $user, periods: $periods ?? 1);
                $registration->update(['invoice_id' => $invoice->id, 'status' => 'menunggu_bayar']);
            }
            AuditLog::record($user, 'member_registration.submitted', $registration, $organization->id);

            return $registration;
        });
    }
}
