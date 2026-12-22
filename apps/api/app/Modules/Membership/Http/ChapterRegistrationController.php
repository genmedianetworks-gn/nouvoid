<?php

namespace App\Modules\Membership\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Membership\Actions\ApplyChapter;
use App\Modules\Membership\Actions\ReviewChapter;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\RegistrationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChapterRegistrationController extends Controller
{
    use ReadsIdempotencyKey, RespondsWithPages;

    private const STATUSES = ['screening', 'moderasi', 'menunggu_bayar', 'disetujui', 'ditolak', 'dibatalkan'];

    public function __construct(private readonly RegistrationResource $resource, private readonly RegistrationAccess $access) {}

    public function store(Request $request, ApplyChapter $apply): JsonResponse
    {
        $data = $request->validate([
            'regional_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:150'],
            'region' => ['required', 'string', 'max:100'],
            'full_name' => ['required', 'string', 'max:150'],
            'city' => ['required', 'string', 'max:100'],
            'mandate_basis' => ['required', 'string', 'max:2000'],
            'term_ends_on' => ['required', 'date_format:Y-m-d', 'after:'.now('Asia/Jakarta')->toDateString()],
            'adart_version' => ['required', 'string', 'max:20'],
            'adart_accepted' => ['required', 'accepted'],
        ]);
        $registration = $apply->handle($request->user(), $data, $this->idempotencyKey($request));

        return $this->respond($request, $registration, $registration->wasRecentlyCreated ? 201 : 200);
    }

    public function mine(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $user = $request->user();

        return $this->page(ChapterRegistration::query()->where('user_id', $user->id)->orderByDesc('id')->paginate(20),
            fn (ChapterRegistration $r) => $this->resource->chapter($r, $user));
    }

    /** Antrean pemeriksa. Yang bukan pengurus pusat atau regional mendapat daftar kosong. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $regionals = $this->access->queueRegionalIds($user);

        $page = ChapterRegistration::query()
            ->when($regionals !== null, fn ($q) => $q->whereIn('regional_id', $regionals))
            ->when($filters['status'] ?? null,
                fn ($q, $status) => $q->where('status', $status),
                fn ($q) => $q->whereIn('status', ChapterRegistration::OPEN))
            ->orderBy('id')->paginate(20);

        return $this->page($page, fn (ChapterRegistration $r) => $this->resource->chapter($r, $user));
    }

    public function show(Request $request, ChapterRegistration $chapterRegistration): JsonResponse
    {
        $this->requireVisible($request, $chapterRegistration);

        return $this->respond($request, $chapterRegistration);
    }

    public function screen(Request $request, ChapterRegistration $chapterRegistration, ReviewChapter $review): JsonResponse
    {
        $this->requireVisible($request, $chapterRegistration);
        abort_unless($this->access->canScreen($request->user(), $chapterRegistration), 403);
        [$approve, $reason] = $this->decision($request);

        return $this->respond($request, $review->screen($request->user(), $chapterRegistration, $approve, $reason));
    }

    public function moderate(Request $request, ChapterRegistration $chapterRegistration, ReviewChapter $review): JsonResponse
    {
        $this->requireModerator($request, $chapterRegistration);
        [$approve, $reason] = $this->decision($request);

        return $this->respond($request, $review->moderate($request->user(), $chapterRegistration, $approve, $reason));
    }

    public function approve(Request $request, ChapterRegistration $chapterRegistration, ReviewChapter $review): JsonResponse
    {
        $this->requireModerator($request, $chapterRegistration);

        return $this->respond($request, $review->approve($request->user(), $chapterRegistration));
    }

    public function cancel(Request $request, ChapterRegistration $chapterRegistration, ReviewChapter $review): JsonResponse
    {
        $this->requireVisible($request, $chapterRegistration);
        abort_unless($chapterRegistration->user_id === $request->user()->id, 403);

        return $this->respond($request, $review->cancel($request->user(), $chapterRegistration));
    }

    /** @return array{bool, ?string} */
    private function decision(Request $request): array
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['setuju', 'tolak'])],
            'reason' => ['nullable', 'required_if:decision,tolak', 'string', 'max:500'],
        ]);

        return [$data['decision'] === 'setuju', $data['reason'] ?? null];
    }

    private function requireVisible(Request $request, ChapterRegistration $registration): void
    {
        abort_unless($this->access->canViewChapter($request->user(), $registration), 404);
    }

    private function requireModerator(Request $request, ChapterRegistration $registration): void
    {
        $this->requireVisible($request, $registration);
        abort_unless($this->access->canModerate($request->user()), 403);
    }

    private function respond(Request $request, ChapterRegistration $registration, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->resource->chapter($registration->refresh(), $request->user())], $status);
    }
}
