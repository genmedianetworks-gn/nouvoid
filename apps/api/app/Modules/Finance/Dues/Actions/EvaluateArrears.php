<?php

namespace App\Modules\Finance\Dues\Actions;

use App\Modules\Finance\Dues\Deadlines;
use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Dues\Models\OrgSubscription;
use App\Modules\Finance\Dues\Models\RegionalDue;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\OrgMember;
use Illuminate\Support\Facades\DB;

/** Menerapkan akibat tenggat yang lewat. Aman diulang. */
class EvaluateArrears
{
    public function __construct(private readonly Standing $standing, private readonly Deadlines $deadlines) {}

    public function handle(): int
    {
        $marked = 0;

        foreach ([OrgSubscription::class, RegionalDue::class] as $model) {
            $organizations = [];
            foreach ($model::query()->where('status', 'belum_bayar')->where('due_at', '<', now())->orderBy('id')->get() as $due) {
                if ($this->standing->markOverdue($due)) {
                    $marked++;
                    $organizations[$due->organization_id] = true;
                }
            }
            foreach ($model::query()->where('status', 'menunggak')->orderBy('id')->get() as $due) {
                $this->standing->clearIfOnTime($due);
                $organizations[$due->organization_id] = true;
            }
            foreach (array_keys($organizations) as $id) {
                $this->standing->refreshOrganization($id);
            }
        }

        foreach (MembershipRenewal::query()->where('status', 'belum_bayar')->where('due_at', '<', now())->pluck('id') as $id) {
            $marked += $this->expireRenewal($id) ? 1 : 0;
        }

        foreach (OrgMember::query()->where('organization_type', 'nasional')->whereNull('left_at')->whereNotNull('paid_until')->pluck('member_profile_id') as $id) {
            $this->standing->refreshPrivater($id);
        }

        return $marked;
    }

    private function expireRenewal(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $invoice = MembershipRenewal::query()->findOrFail($id)->invoice()->lockForUpdate()->first();
            $renewal = MembershipRenewal::query()->lockForUpdate()->findOrFail($id);
            if ($renewal->status !== 'belum_bayar' || ! $this->deadlines->overdue($invoice, $renewal->due_at)) {
                return false;
            }

            $before = $renewal->attributesToArray();
            $renewal->update(['status' => 'kedaluwarsa']);
            AuditLog::record(null, 'dues.overdue', $renewal, $renewal->organization_id, $before);

            return true;
        });
    }
}
