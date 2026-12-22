<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Content\MediaStorage;
use App\Modules\Content\Models\Media;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Data usaha dan berkasnya. Akun mana pun boleh mengajukan; tidak memberi hak organisasi apa pun. */
class Applications
{
    private const FIELDS = ['business_name', 'address', 'maps_url', 'hours', 'services', 'whatsapp'];

    public function __construct(private readonly PartnerAccess $access, private readonly MediaStorage $media) {}

    public function create(User $user, array $data): Partner
    {
        if (! Organization::query()->whereKey($data['regional_id'])->where('type', OrganizationType::Regional)->exists()) {
            throw new DomainError('invalid_region', 'Pilih wilayah regional.');
        }

        return DB::transaction(function () use ($user, $data) {
            User::query()->lockForUpdate()->findOrFail($user->id);
            if (Partner::query()->where('owner_user_id', $user->id)->where('kind', $data['kind'])->where('status', '!=', 'dicabut')->exists()) {
                throw new DomainError('partner_exists', 'Anda sudah punya pengajuan untuk partisi ini.', 409);
            }
            $partner = Partner::query()->create(array_intersect_key($data, array_flip(self::FIELDS)) + [
                'owner_user_id' => $user->id, 'kind' => $data['kind'], 'regional_id' => $data['regional_id'],
            ]);
            AuditLog::record($user, 'partner.created', $partner);

            return $partner->refresh();
        });
    }

    /** Ganti alamat atau WhatsApp utama menahan badge sampai diperiksa ulang. */
    public function update(User $user, Partner $partner, array $data): Partner
    {
        return DB::transaction(function () use ($user, $partner, $data) {
            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $this->access->requireOwner($user, $partner);
            $this->access->requireNotRevoked($partner);
            $before = $partner->attributesToArray();
            $partner->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            if ($partner->status === 'lolos' && $partner->isDirty(['address', 'whatsapp'])) {
                $partner->badge_hold_at = now();
            }
            $partner->save();
            AuditLog::record($user, 'partner.updated', $partner, null, $before);

            return $partner;
        });
    }

    public function addDocument(User $user, Partner $partner, string $type, UploadedFile $file): PartnerDocument
    {
        $this->access->requireOwner($user, $partner);
        $this->access->requireNotRevoked($partner);
        if (PartnerDocument::query()->where('partner_id', $partner->id)->whereNull('purged_at')->count() >= 30) {
            throw new DomainError('too_many_documents', 'Berkas sudah terlalu banyak.');
        }
        $media = $this->media->store($user, $file, null);

        return DB::transaction(function () use ($user, $partner, $type, $media) {
            $document = PartnerDocument::query()->create(['partner_id' => $partner->id, 'type' => $type, 'uploaded_by' => $user->id]);
            $this->media->attach($user, $document, [$media->id], 1);

            return $document;
        });
    }

    public function regionalNote(User $user, Partner $partner, string $note): Partner
    {
        abort_unless(in_array($partner->regional_id, $this->access->localRegionalIds($user), true), 404);
        if ($partner->owner_user_id === $user->id) {
            throw new DomainError('self_review', 'Usaha sendiri harus diberi masukan orang lain.', 403);
        }
        $before = $partner->attributesToArray();
        $partner->update(['regional_note' => $note]);
        AuditLog::record($user, 'partner.regional_input', $partner, $partner->regional_id, $before);

        return $partner;
    }

    public function connect(User $user, Partner $partner, int $memberId): void
    {
        $this->access->requireStaff($user, Permission::ReviewPartnerDocuments, $partner);
        DB::table('partner_connected_members')->insertOrIgnore(['partner_id' => $partner->id, 'member_profile_id' => $memberId, 'added_by' => $user->id]);
        AuditLog::record($user, 'partner.connected_member', $partner);
    }

    /** KTP dihapus setelah masa simpan lewat sejak langganan berakhir atau pengajuan ditolak. */
    public function purgeIdentity(): int
    {
        $limit = now()->subDays(RuleSetting::int('partners.ktp_retention_days'));
        $documents = PartnerDocument::query()->where('type', 'ktp')->whereNull('purged_at')->where('created_at', '<', $limit)->get()
            ->filter(function (PartnerDocument $document) use ($limit) {
                $partner = Partner::query()->findOrFail($document->partner_id);
                if ($partner->subscriptions()->where(fn ($q) => $q->whereIn('status', ['pemeriksaan_berkas', 'antre_slot', 'menunggu_bayar'])
                    ->orWhere(fn ($active) => $active->whereIn('status', ['aktif', 'kedaluwarsa', 'diganti', 'dicabut'])->where('ends_at', '>=', $limit)))->exists()) {
                    return false;
                }

                return in_array($partner->status, ['ditolak', 'dicabut'], true)
                    ? $partner->updated_at < $limit
                    : $partner->subscriptions()->whereNotNull('activated_at')->exists();
            });

        foreach ($documents as $document) {
            foreach (Media::query()->where('owner_type', PartnerDocument::KIND)->where('owner_id', $document->id)->get() as $media) {
                Storage::disk(config('filesystems.media_disk'))->delete(array_column($media->variants, 'path'));
                $media->delete();
            }
            $document->update(['purged_at' => now()]);
            AuditLog::record(null, 'partner_document.purged', $document);
        }

        return $documents->count();
    }
}
