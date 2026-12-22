<?php

namespace App\Modules\Membership\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\Idempotent;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Pendaftar adalah calon ketua chapter itu. */
class ApplyChapter
{
    use ChecksChapterName, HandlesRegistrations, Idempotent;

    public function handle(User $user, array $data, string $key): ChapterRegistration
    {
        $fields = [
            'regional_id' => (int) $data['regional_id'], 'name' => $data['name'], 'region' => $data['region'],
            'head_full_name' => $data['full_name'], 'head_city' => $data['city'],
            'mandate_basis' => $data['mandate_basis'], 'term_ends_on' => $data['term_ends_on'],
        ];
        $fingerprint = $this->fingerprint($fields);

        try {
            return DB::transaction(function () use ($user, $data, $key, $fields, $fingerprint) {
                $user = $this->lockUser($user->id);
                $existing = ChapterRegistration::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
                if ($replay = $this->replay($existing, $fingerprint)) {
                    return $replay;
                }

                $this->requireNoOpenRegistration($user);
                $this->requireEligibleHead($user->memberProfile()->first());
                $this->requireCurrentAdart($data['adart_version']);

                $regional = Organization::query()->where('type', OrganizationType::Regional)->find($fields['regional_id']);
                if ($regional === null || ! $regional->isPubliclyVisible()) {
                    throw new DomainError('regional_not_open', 'Regional tujuan tidak tersedia.');
                }
                $this->requireFreeName($regional->id, $fields['name']);

                $registration = ChapterRegistration::query()->create($fields + [
                    'user_id' => $user->id, 'status' => 'screening',
                    'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
                ]);
                $this->acceptAdart($user, 'registrasi_chapter', $registration->id);
                AuditLog::record($user, 'chapter_registration.submitted', $registration, $regional->id);

                return $registration;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Dua pendaftar memilih nama yang sama bersamaan.
            if (str_contains($e->getMessage(), 'chapter_registrations_one_open_per_name')) {
                throw $this->nameTaken();
            }
            throw $e;
        }
    }
}
