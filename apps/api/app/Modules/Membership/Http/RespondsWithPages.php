<?php

namespace App\Modules\Membership\Http;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

trait RespondsWithPages
{
    private function page(LengthAwarePaginator $page, Closure $shape): JsonResponse
    {
        return response()->json([
            'data' => collect($page->items())->map($shape),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }
}
