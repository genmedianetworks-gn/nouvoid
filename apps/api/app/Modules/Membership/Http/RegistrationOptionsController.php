<?php

namespace App\Modules\Membership\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Membership\Actions\ApplyMember;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;

/** Isian formulir registrasi. Tarif privater berlaku nasional; tarif chapter tidak pernah ada di sini. */
class RegistrationOptionsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $schedule = FeeSchedule::current(Organization::national(), InvoicePurpose::MemberRegistration);

        return response()->json(['data' => [
            'adart_version' => RuleSetting::string('membership.adart_version'),
            'privater' => $schedule === null || $schedule->period_unit === 'sekali' ? null : [
                'amount' => $schedule->amount,
                'period_unit' => $schedule->period_unit,
                'periods' => $schedule->period_unit === 'bulan' ? ApplyMember::MONTHLY_PERIODS : [1],
            ],
        ]]);
    }
}
