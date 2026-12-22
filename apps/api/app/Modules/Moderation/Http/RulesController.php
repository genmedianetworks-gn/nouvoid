<?php

namespace App\Modules\Moderation\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Moderation\Models\RuleAcceptance;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RulesController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $version = RuleSetting::string('community.rules_version');

        return response()->json(['data' => [
            'version' => $version,
            'rules' => RuleSetting::list('community.rules'),
            'accepted' => RuleAcceptance::query()->where('user_id', $request->user()->id)->where('version', $version)->exists(),
        ]]);
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'string', 'max:20']]);
        if ($data['version'] !== RuleSetting::string('community.rules_version')) {
            throw new DomainError('rules_version_outdated', 'Aturan komunitas sudah diperbarui. Baca lagi.', 409);
        }
        RuleAcceptance::query()->insertOrIgnore(['user_id' => $request->user()->id, 'version' => $data['version'], 'accepted_at' => now()]);

        return $this->show($request);
    }
}
