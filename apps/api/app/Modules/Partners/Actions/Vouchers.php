<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\Voucher;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Vouchers
{
    public function __construct(private readonly PartnerAccess $access, private readonly ForumAccess $members) {}

    public function create(User $user, Partner $partner, array $data): Voucher
    {
        $this->access->requireOwner($user, $partner);
        $this->access->requireNotRevoked($partner);
        if (! $partner->benefit('vouchers')) {
            throw new DomainError('package_feature_unavailable', 'Voucher hanya untuk Premium ke atas.', 403);
        }

        return DB::transaction(function () use ($user, $partner, $data) {
            Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $attributes = array_intersect_key($data, array_flip(['title', 'terms', 'valid_from', 'valid_until', 'quota']))
                + ['partner_id' => $partner->id];
            // Kiriman ulang pengajuan yang belum diputus tidak membuat voucher kedua.
            $same = Voucher::query()->where($attributes)->where('status', 'diajukan')->first();
            if ($same !== null) {
                return $same;
            }
            $voucher = Voucher::query()->create($attributes);
            AuditLog::record($user, 'partner_voucher.created', $voucher);

            return $voucher->refresh();
        });
    }

    public function decide(User $reviewer, Voucher $voucher, bool $approve, ?string $reason): Voucher
    {
        $this->access->requireStaff($reviewer, Permission::ApprovePartnerMaterial, $voucher->partner);

        return DB::transaction(function () use ($reviewer, $voucher, $approve, $reason) {
            $voucher = Voucher::query()->lockForUpdate()->findOrFail($voucher->id);
            // Admin juga boleh menghentikan voucher yang sudah berjalan.
            if (! in_array($voucher->status, $approve ? ['diajukan'] : ['diajukan', 'disetujui'], true)) {
                throw new DomainError('already_decided', 'Voucher ini sudah diputus.', 409);
            }
            $before = $voucher->attributesToArray();
            $voucher->update([
                'status' => $approve ? 'disetujui' : ($voucher->status === 'disetujui' ? 'dihentikan' : 'ditolak'),
                'reviewed_by' => $reviewer->id, 'rejection_reason' => $approve ? null : $reason,
            ]);
            AuditLog::record($reviewer, 'partner_voucher.decided', $voucher, null, $before);

            return $voucher;
        });
    }

    /** Satu kode per anggota; klaim ulang mengembalikan kode yang sama. */
    public function claim(User $user, Voucher $voucher): string
    {
        $member = $this->members->member($user);

        return DB::transaction(function () use ($user, $member, $voucher) {
            $voucher = Voucher::query()->lockForUpdate()->findOrFail($voucher->id);
            $code = DB::table('partner_voucher_claims')->where('voucher_id', $voucher->id)->where('member_profile_id', $member->id)->value('code');
            if ($code !== null) {
                return $code;
            }
            $partner = $voucher->partner;
            $today = EffectivePermissions::today();
            abort_unless($voucher->status === 'disetujui' && $partner->status === 'lolos' && $partner->benefit('vouchers')
                && $voucher->valid_from->toDateString() <= $today && $voucher->valid_until->toDateString() >= $today, 404);
            if ($this->access->isOwner($user, $partner)) {
                throw new DomainError('self_review', 'Tidak bisa mengklaim voucher sendiri.', 403);
            }
            if ($voucher->claimed >= $voucher->quota) {
                throw new DomainError('voucher_sold_out', 'Kuota voucher sudah habis.', 409);
            }
            $code = Str::upper(Str::random(10));
            DB::table('partner_voucher_claims')->insert(['voucher_id' => $voucher->id, 'member_profile_id' => $member->id, 'code' => $code]);
            $voucher->update(['claimed' => $voucher->claimed + 1]);

            return $code;
        });
    }
}
