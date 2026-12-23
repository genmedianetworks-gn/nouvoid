<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Community\Models\Thread;
use App\Modules\Content\MediaStorage;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Moderation\Violations;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerSubscription;
use App\Modules\Partners\Models\Placement;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Pin dan banner. Jatah per bulan kalender WIB dihitung dari baris penempatan bulan itu,
 * sehingga sisa bulan lalu tidak pernah terbawa.
 */
class Placements
{
    private const QUOTA = ['pin_thread' => 'pins_per_month', 'banner_kategori' => 'category_banners_per_month'];

    public function __construct(
        private readonly PartnerAccess $access,
        private readonly MediaStorage $media,
        private readonly Violations $violations,
        private readonly IssueInvoice $invoices,
    ) {}

    /** Pakai jatah paket. */
    public function create(User $user, Partner $partner, string $type, array $data, ?UploadedFile $image): Placement
    {
        return DB::transaction(function () use ($user, $partner, $type, $data, $image) {
            [$partner, $subscription] = $this->lockSubscribed($user, $partner);
            $attributes = $this->prepare($user, $partner, $type, $data);
            // Banner yang sama persis dalam dua menit adalah kiriman ulang, bukan jatah kedua.
            if ($type !== 'pin_thread') {
                $same = Placement::query()->where('partner_id', $partner->id)->where('type', $type)->where('source', 'jatah')
                    ->where('status', 'diajukan')->where('forum_category_id', $attributes['forum_category_id'])
                    ->where('starts_at', $attributes['starts_at'])->where('created_at', '>=', now()->subMinutes(2))->first();
                if ($same !== null) {
                    return $same;
                }
            }
            $month = $this->month($attributes['starts_at']);
            $limit = $type === 'banner_home'
                ? (int) ($subscription->package->benefits['home_banner_rotation'] ?? false)
                : (int) ($subscription->package->benefits[self::QUOTA[$type]] ?? 0);
            if ($limit === 0) {
                throw new DomainError('package_feature_unavailable', 'Paket Anda tidak mendapat jatah ini.', 403);
            }
            if ($this->violations->countForUser($partner->owner_user_id, $month) >= RuleSetting::int('partners.violations_forfeit')) {
                throw new DomainError('quota_forfeited', 'Jatah bulan itu hangus karena pelanggaran konten.', 409);
            }
            if ($this->used($partner, $type, $month) >= $limit) {
                throw new DomainError('quota_exhausted', 'Jatah bulan itu sudah habis.', 409);
            }

            $placement = $this->store($user, $partner, $type, $attributes, 'jatah', $image);
            if ($type === 'pin_thread') {
                $this->use($placement, $subscription, $user->id);
            }

            return $placement->refresh();
        });
    }

    /** Beli satuan: tagihan biasa lewat invoice; tayang hanya setelah pembayaran terverifikasi. */
    public function purchase(User $user, Partner $partner, string $type, array $data, ?UploadedFile $image, string $key): Placement
    {
        return DB::transaction(function () use ($user, $partner, $type, $data, $image, $key) {
            [$partner] = $this->lockSubscribed($user, $partner);
            $invoiceKey = "mitra-satuan-{$partner->id}-{$key}";
            if ($previous = Invoice::query()->where('idempotency_key', $invoiceKey)->first()) {
                return Placement::query()->findOrFail($previous->reference_id);
            }
            $placement = $this->store($user, $partner, $type, $this->prepare($user, $partner, $type, $data), 'satuan', $image);
            $invoice = $this->invoices->handle(
                Organization::national(), $user, InvoicePurpose::PartnerService, 'partner_placements', $placement->id,
                $invoiceKey, RuleSetting::int("partners.unit_price.{$type}"),
            );
            $placement->update(['invoice_id' => $invoice->id]);

            return $placement->refresh();
        });
    }

    /** Di dalam transaksi verifikasi: pin satuan mulai tayang saat lunas. */
    public function paid(Invoice $invoice): void
    {
        if ($invoice->purpose !== InvoicePurpose::PartnerService || $invoice->status !== InvoiceStatus::Paid) {
            return;
        }
        $placement = Placement::query()->where('invoice_id', $invoice->id)->lockForUpdate()->with('partner')->first();
        if ($placement === null) {
            return;
        }
        if ($placement->partner->status === 'dicabut' || $placement->status === 'dibatalkan') {
            throw new DomainError('placement_cancelled', 'Penempatan ini sudah dibatalkan. Tolak pembayarannya.', 409);
        }
        if ($placement->type === 'pin_thread') {
            $placement->update(['starts_at' => now(), 'ends_at' => now()->addDays(RuleSetting::int('partners.pin_days'))]);
        }
    }

    public function decide(User $reviewer, Placement $placement, bool $approve, ?string $reason): Placement
    {
        return DB::transaction(function () use ($reviewer, $placement, $approve, $reason) {
            $partner = Partner::query()->lockForUpdate()->findOrFail($placement->partner_id);
            $this->access->requireStaff($reviewer, Permission::ApprovePartnerMaterial, $partner);
            $placement = Placement::query()->lockForUpdate()->findOrFail($placement->id);
            if ($placement->status !== 'diajukan') {
                throw new DomainError('already_decided', 'Materi ini sudah diputus.', 409);
            }
            if ($approve && now()->addHours(RuleSetting::int('partners.banner_lead_hours'))->greaterThan($placement->starts_at)) {
                throw new DomainError('banner_too_soon', 'Persetujuan paling lambat 2 hari sebelum tayang.');
            }
            $before = $placement->attributesToArray();
            $placement->update([
                'status' => $approve ? 'disetujui' : 'ditolak', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(),
                'rejection_reason' => $approve ? null : $reason,
            ]);
            AuditLog::record($reviewer, 'partner_placement.decided', $placement, null, $before);
            $subscription = $partner->current();
            if ($approve && $placement->source === 'jatah' && $subscription !== null) {
                $this->use($placement, $subscription, $reviewer->id);
            }

            return $placement;
        });
    }

    /** Yang sedang tayang: disetujui, lunas bila dibeli satuan, dan mitranya masih berlangganan. */
    public function live(): Builder
    {
        return Placement::query()->where('status', 'disetujui')->where('starts_at', '<=', now())->where('ends_at', '>', now())
            ->where(fn ($q) => $q->whereNull('invoice_id')->orWhereHas('invoice', fn ($i) => $i->where('status', InvoiceStatus::Paid)))
            ->whereHas('partner', fn ($q) => $q->where('status', 'lolos')->whereHas('subscriptions', fn ($s) => $s->current()));
    }

    /** Dua pelanggaran dalam sebulan: jatah bulan itu hangus, yang belum tayang dibatalkan. */
    public function violated(int $userId): void
    {
        $month = now('Asia/Jakarta')->format('Y-m');
        if ($this->violations->countForUser($userId, $month) < RuleSetting::int('partners.violations_forfeit')) {
            return;
        }
        $start = CarbonImmutable::parse("{$month}-01", 'Asia/Jakarta');
        Placement::query()->whereHas('partner', fn ($q) => $q->where('owner_user_id', $userId))->where('source', 'jatah')
            ->whereIn('status', ['diajukan', 'disetujui'])->where('starts_at', '>', now())->where('starts_at', '<', $start->addMonth()->utc())
            ->get()->each(function (Placement $placement) {
                $before = $placement->attributesToArray();
                $placement->update(['status' => 'dibatalkan']);
                AuditLog::record(null, 'partner_placement.forfeited', $placement, null, $before);
            });
    }

    public function used(Partner $partner, string $type, string $month): int
    {
        $start = CarbonImmutable::parse("{$month}-01", 'Asia/Jakarta');

        return Placement::query()->where('partner_id', $partner->id)->where('type', $type)->where('source', 'jatah')
            ->where('status', '!=', 'ditolak')->where('starts_at', '>=', $start->utc())->where('starts_at', '<', $start->addMonth()->utc())->count();
    }

    public function month(CarbonImmutable $moment): string
    {
        return $moment->setTimezone('Asia/Jakarta')->format('Y-m');
    }

    /** @return array{Partner, PartnerSubscription} */
    private function lockSubscribed(User $user, Partner $partner): array
    {
        $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
        $this->access->requireOwner($user, $partner);
        $this->access->requireNotRevoked($partner);
        $subscription = $partner->current()
            ?? throw new DomainError('package_feature_unavailable', 'Perlu langganan aktif.', 403);

        return [$partner, $subscription];
    }

    /** Target harus relevan dengan usaha mitra; waktu tayang ditentukan server. */
    private function prepare(User $user, Partner $partner, string $type, array $data): array
    {
        $relevant = "relevant_{$partner->kind}";
        if ($type === 'pin_thread') {
            $thread = Thread::query()->with('category', 'author')->find($data['thread_id'] ?? null);
            if ($thread === null || $thread->isHidden() || $thread->author->user_id !== $user->id) {
                throw new DomainError('thread_not_pinnable', 'Hanya thread Anda sendiri yang bisa di-pin.');
            }
            $this->requireRelevant((bool) $thread->category->{$relevant});
            if (Placement::query()->where('thread_id', $thread->id)->where('status', 'disetujui')->where('ends_at', '>', now())->exists()) {
                throw new DomainError('already_pinned', 'Thread ini masih di-pin.', 409);
            }

            return [
                'thread_id' => $thread->id, 'forum_category_id' => $thread->category_id, 'status' => 'disetujui',
                'starts_at' => CarbonImmutable::now(), 'ends_at' => CarbonImmutable::now()->addDays(RuleSetting::int('partners.pin_days')),
            ];
        }

        $starts = CarbonImmutable::parse($data['starts_at'], 'Asia/Jakarta')->utc();
        if (CarbonImmutable::now()->addHours(RuleSetting::int('partners.banner_lead_hours'))->greaterThan($starts)) {
            throw new DomainError('banner_too_soon', 'Banner diajukan paling lambat 2 hari sebelum tayang.');
        }
        $category = null;
        if ($type === 'banner_kategori') {
            $category = ForumCategory::query()->find($data['forum_category_id'] ?? null);
            $this->requireRelevant((bool) $category?->{$relevant});
        }

        return [
            'forum_category_id' => $category?->id, 'status' => 'diajukan', 'starts_at' => $starts,
            'ends_at' => $starts->addDays(RuleSetting::int('partners.banner_days')),
        ];
    }

    private function requireRelevant(bool $relevant): void
    {
        if (! $relevant) {
            throw new DomainError('category_not_relevant', 'Kategori itu tidak relevan dengan usaha Anda.');
        }
    }

    private function store(User $user, Partner $partner, string $type, array $attributes, string $source, ?UploadedFile $image): Placement
    {
        $banner = $type !== 'pin_thread';
        if ($banner && $image === null) {
            throw new DomainError('media_not_available', 'Unggah gambar banner.');
        }
        $placement = Placement::query()->create($attributes + ['partner_id' => $partner->id, 'type' => $type, 'source' => $source]);
        if ($banner) {
            $this->media->attach($user, $placement, [$this->media->store($user, $image, $partner->business_name)->id], 1);
        }
        AuditLog::record($user, 'partner_placement.created', $placement);

        return $placement;
    }

    private function use(Placement $placement, PartnerSubscription $subscription, int $recordedBy): void
    {
        DB::table('partner_benefit_usage')->insert([
            'partner_id' => $placement->partner_id, 'subscription_id' => $subscription->id, 'type' => $placement->type,
            'placement_id' => $placement->id, 'used_on' => now('Asia/Jakarta')->toDateString(),
            'value' => RuleSetting::int("partners.unit_price.{$placement->type}"), 'recorded_by' => $recordedBy,
        ]);
    }
}
