<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Ops\Health;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    /**
     * Status layanan. Sengaja tidak memuat versi, host, atau pesan error.
     */
    public function __invoke(Health $health): JsonResponse
    {
        ['healthy' => $healthy, 'checks' => $checks] = $health->check();

        return response()->json(['status' => $healthy ? 'ok' : 'fail', 'checks' => $checks], $healthy ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
