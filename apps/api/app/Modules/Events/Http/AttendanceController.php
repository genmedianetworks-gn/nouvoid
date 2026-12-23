<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Modules\Events\Actions\Attendance;
use App\Modules\Events\CheckinCode;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    use ReadsIdempotencyKey;

    public function __construct(
        private readonly EventAccess $access,
        private readonly Attendance $attendance,
        private readonly CheckinCode $code,
        private readonly EventResource $resource,
    ) {}

    public function registerGuest(Request $request, Event $event): JsonResponse
    {
        abort_unless($this->access->canView(null, $event), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:20'],
            'consent' => ['accepted'],
        ]);
        $registration = $this->attendance->registerGuest($event, trim($data['name']), $data['phone'], $this->idempotencyKey($request));

        return response()->json(['data' => $this->own($registration) + ['token' => $this->code->token($registration)]],
            $registration->wasRecentlyCreated ? 201 : 200);
    }

    public function showGuest(Request $request, EventRegistration $registration): JsonResponse
    {
        $this->ownsAsGuest($request, $registration);

        return response()->json(['data' => $this->own($registration)]);
    }

    public function cancelGuest(Request $request, EventRegistration $registration): JsonResponse
    {
        $this->ownsAsGuest($request, $registration);

        return response()->json(['data' => $this->own($this->attendance->cancel(null, $registration))]);
    }

    public function register(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->access->canView($user, $event), 404);
        $request->validate(['consent' => ['accepted']]);
        $member = $user->memberProfile
            ?? throw new DomainError('membership_required', 'Akun ini belum punya profil anggota. Daftar lewat formulir umum.');
        $registration = $this->attendance->registerMember($user, $member, $event, $this->idempotencyKey($request));

        return response()->json(['data' => $this->own($registration)], $registration->wasRecentlyCreated ? 201 : 200);
    }

    public function mine(Request $request): JsonResponse
    {
        $member = $request->user()->memberProfile;
        $rows = $member === null ? collect() : EventRegistration::query()->where('member_profile_id', $member->id)
            ->with('event.organization')->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (EventRegistration $r) => $this->own($r))]);
    }

    /** Pemilik (anggota) atau panitia. */
    public function cancel(Request $request, EventRegistration $registration): JsonResponse
    {
        $user = $request->user();
        $event = $registration->event;
        $owner = $registration->member_profile_id !== null && $registration->member_profile_id === $user->memberProfile?->id;
        abort_unless($owner || $this->access->canAttend($user, $event), 404);
        $registration = $this->attendance->cancel($user, $registration);

        return response()->json(['data' => $owner ? $this->own($registration) : $this->row($registration)]);
    }

    public function index(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event);
        $request->validate(['q' => ['nullable', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = $event->registrations()->with(['memberProfile', 'goods'])
            ->when($request->query('q'), fn ($q, $term) => $q->whereRaw('(display_name ilike ? or guest_name ilike ? or phone_last4 = ?)',
                ['%'.addcslashes($term, '%_\\').'%', '%'.addcslashes($term, '%_\\').'%', $term]))
            ->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn (EventRegistration $r) => $this->row($r)),
            'summary' => [
                'registered' => $event->registrations()->whereNotIn('status', ['batal', 'dikembalikan', 'menunggu_bayar'])->count(),
                'attended' => $event->registrations()->where('status', 'hadir')->count(),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function checkIn(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event);
        $data = $request->validate([
            'code' => ['required_without:registration_id', 'string', 'max:100'],
            'registration_id' => ['required_without:code', 'integer'],
        ]);
        [$registration, $already] = $this->attendance->checkIn($request->user(), $event, $data['code'] ?? null,
            isset($data['registration_id']) ? (int) $data['registration_id'] : null);

        return response()->json(['data' => $this->row($registration) + ['already_checked_in' => $already]]);
    }

    private function allow(Request $request, Event $event): void
    {
        abort_unless($this->access->canView($request->user(), $event), 404);
        abort_unless($this->access->canAttend($request->user(), $event), 403);
    }

    private function ownsAsGuest(Request $request, EventRegistration $registration): void
    {
        abort_unless($registration->member_profile_id === null
            && $this->code->ownsToken($registration, (string) $request->header('X-Registration-Token')), 404);
    }

    /** Untuk peserta sendiri: berisi kode kehadiran. */
    private function own(EventRegistration $registration): array
    {
        return [
            'id' => $registration->id,
            'status' => $registration->status,
            'checked_in_at' => EventResource::time($registration->checked_in_at),
            'qr' => $registration->status === 'batal' ? null : $this->code->qr($registration),
            'can_cancel' => $registration->status === 'terdaftar' && in_array($registration->event->status, Event::OPEN, true),
            'event' => $this->resource->summary($registration->event),
        ];
    }

    /** Untuk panitia: tanpa nomor HP penuh dan tanpa kode kehadiran. */
    private function row(EventRegistration $registration): array
    {
        return [
            'id' => $registration->id,
            'name' => $registration->guest_name ?? $registration->display_name,
            'is_member' => $registration->member_profile_id !== null,
            'phone_last4' => $registration->phone_last4,
            'status' => $registration->status,
            'checked_in_at' => EventResource::time($registration->checked_in_at),
            'checkin_method' => $registration->checkin_method,
            // Barang paket yang perlu diserahkan di meja check-in.
            'goods_status' => $registration->goods_status,
            'handover_method' => $registration->handover_method,
            'goods' => EventMoneyResource::goods($registration),
        ];
    }
}
