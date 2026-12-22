<?php

namespace App\Modules\Membership\Http;

use App\Http\Controllers\Controller;
use App\Modules\Membership\Models\Motorcycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class MotorcycleController extends Controller
{
    use ResolvesOwnProfile;

    public function index(Request $request): JsonResponse
    {
        $motorcycles = $this->ownProfile($request)->motorcycles()->orderBy('id')->get();

        return response()->json(['data' => $motorcycles->map($this->present(...))]);
    }

    public function store(MotorcycleRequest $request): JsonResponse
    {
        $motorcycle = $this->ownProfile($request)->motorcycles()->create($request->validated());

        return response()->json(['data' => $this->present($motorcycle->refresh())], 201);
    }

    public function update(MotorcycleRequest $request, int $motorcycle): JsonResponse
    {
        $model = $this->owned($request, $motorcycle);
        Gate::authorize('update', $model);
        $model->update($request->validated());

        return response()->json(['data' => $this->present($model)]);
    }

    public function destroy(Request $request, int $motorcycle): Response
    {
        $model = $this->owned($request, $motorcycle);
        Gate::authorize('delete', $model);
        $model->delete();

        return response()->noContent();
    }

    /** Motor orang lain dijawab 404 agar keberadaannya tidak bocor. */
    private function owned(Request $request, int $id): Motorcycle
    {
        return $this->ownProfile($request)->motorcycles()->findOrFail($id);
    }

    private function present(Motorcycle $motorcycle): array
    {
        return $motorcycle->only(['id', 'variant', 'year', 'color', 'modification']);
    }
}
