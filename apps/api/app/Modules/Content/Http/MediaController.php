<?php

namespace App\Modules\Content\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\ForumAccess;
use App\Modules\Content\MediaStorage;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Partners\Models\Partner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MediaController extends Controller
{
    public function store(Request $request, ForumAccess $access, MediaStorage $storage, EffectivePermissions $permissions): JsonResponse
    {
        $data = $request->validate([
            'image' => ['required', 'file', 'max:'.RuleSetting::int('media.max_kb')],
            'alt_text' => ['nullable', 'string', 'max:200'],
        ]);
        // Pemilik usaha mitra boleh mengunggah foto listing walau bukan anggota.
        // Begitu juga penjual merchandise untuk foto produk.
        if (! $permissions->holdsAnywhere($request->user(), Permission::SellMerchandise)
            && ! Partner::query()->where('owner_user_id', $request->user()->id)->where('status', 'lolos')->exists()) {
            $access->writer($request->user());
        }

        return response()->json(['data' => $storage->shape($storage->store($request->user(), $data['image'], $data['alt_text'] ?? null))], 201);
    }
}
