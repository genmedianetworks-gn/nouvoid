<?php

namespace App\Modules\Partners\Http;

use App\Http\Controllers\Controller;
use App\Modules\Partners\Actions\Engagement;
use App\Modules\Partners\Actions\Reviews;
use App\Modules\Partners\Actions\Vouchers;
use App\Modules\Partners\Models\Inquiry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerReview;
use App\Modules\Partners\Models\Voucher;
use App\Modules\Partners\PartnerPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Interaksi anggota dengan mitra. */
class MemberController extends Controller
{
    public function __construct(private readonly PartnerPresenter $presenter, private readonly Engagement $engagement) {}

    public function review(Request $request, Partner $partner, Reviews $reviews): JsonResponse
    {
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'body' => ['required', 'string', 'max:1000']]);
        $review = $reviews->create($request->user(), $partner, (int) $data['rating'], $data['body']);

        return response()->json(['data' => $this->presenter->review($review, $request->user())], 201);
    }

    public function reply(Request $request, PartnerReview $partnerReview, Reviews $reviews): JsonResponse
    {
        $data = $request->validate(['reply' => ['required', 'string', 'max:1000']]);

        return response()->json(['data' => $this->presenter->review($reviews->reply($request->user(), $partnerReview, $data['reply']), $request->user())]);
    }

    public function whatsapp(Request $request, Partner $partner): JsonResponse
    {
        $url = $this->engagement->whatsappClick($request->user(), $partner, (string) $request->input('source', 'langsung'));

        return response()->json(['data' => ['url' => $url]]);
    }

    public function lead(Request $request, Partner $partner): JsonResponse
    {
        $data = $request->validate(['type' => ['required', Rule::in(['penawaran', 'servis'])]]);
        $this->engagement->lead($request->user(), $partner, $data['type']);

        return response()->json(['data' => ['sent' => true]], 201);
    }

    public function ask(Request $request, Partner $partner): JsonResponse
    {
        $data = $request->validate(['type' => ['required', Rule::in(['chat', 'komplain'])], 'body' => ['required', 'string', 'max:1000']]);
        $inquiry = $this->engagement->ask($request->user(), $partner, $data['type'], $data['body']);

        return response()->json(['data' => $this->presenter->inquiry($inquiry->refresh())], 201);
    }

    public function inquiries(Request $request): JsonResponse
    {
        return response()->json(['data' => Inquiry::query()->where('member_user_id', $request->user()->id)->orderByDesc('id')->limit(50)->get()
            ->map(fn (Inquiry $i) => $this->presenter->inquiry($i))->all()]);
    }

    public function messages(Request $request, Inquiry $inquiry): JsonResponse
    {
        $this->engagement->requireParticipant($request->user(), $inquiry);

        return $this->thread($request, $inquiry);
    }

    public function send(Request $request, Inquiry $inquiry): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:1000']]);
        $this->engagement->send($request->user(), $inquiry, $data['body']);

        return $this->thread($request, $inquiry);
    }

    public function vouchers(Request $request): JsonResponse
    {
        $today = now('Asia/Jakarta')->toDateString();
        $claims = DB::table('partner_voucher_claims')->join('member_profiles', 'member_profiles.id', '=', 'partner_voucher_claims.member_profile_id')
            ->where('member_profiles.user_id', $request->user()->id)->pluck('code', 'voucher_id');
        $vouchers = Voucher::query()->where('status', 'disetujui')->where('valid_from', '<=', $today)->where('valid_until', '>=', $today)
            ->with('partner')->orderByDesc('id')->limit(100)->get()
            ->filter(fn (Voucher $v) => $v->partner->status === 'lolos' && $v->partner->benefit('vouchers'));

        return response()->json(['data' => $vouchers->map(fn (Voucher $v) => $this->presenter->voucher($v) + ['code' => $claims[$v->id] ?? null])->values()->all()]);
    }

    public function claim(Request $request, Voucher $voucher, Vouchers $vouchers): JsonResponse
    {
        return response()->json(['data' => ['code' => $vouchers->claim($request->user(), $voucher)]]);
    }

    private function thread(Request $request, Inquiry $inquiry): JsonResponse
    {
        return response()->json(['data' => DB::table('partner_inquiry_messages')->where('inquiry_id', $inquiry->id)->orderBy('id')->get()
            ->map(fn ($m) => ['id' => $m->id, 'body' => $m->body, 'mine' => $m->sender_user_id === $request->user()->id, 'created_at' => $m->created_at])->all()]);
    }
}
