<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\Models\Votable;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class CancelRequest
{
    public function handle(User $user, Votable $request): Votable
    {
        return DB::transaction(function () use ($user, $request) {
            $request = $request->newQuery()->lockForUpdate()->findOrFail($request->getKey());
            if ($request->submitter_user_id !== $user->id) {
                throw new DomainError('forbidden', 'Hanya pengaju yang boleh membatalkan.', 403);
            }
            if (! in_array($request->status, ['diajukan', 'disetujui'], true)) {
                throw new DomainError('not_cancellable', 'Pengajuan ini tidak bisa dibatalkan lagi.', 409);
            }

            $before = $request->attributesToArray();
            $request->update(['status' => 'dibatalkan']);
            AuditLog::record($user, "{$request->auditPrefix()}.cancelled", $request, $request->organization_id, $before);

            return $request;
        });
    }
}
