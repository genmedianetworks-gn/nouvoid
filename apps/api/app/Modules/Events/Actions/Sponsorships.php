<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Events\Models\SponsorshipAgreement;
use App\Modules\Events\Models\SponsorshipDeliverable;
use App\Modules\Events\Models\SponsorshipPublicProof;
use App\Modules\Events\Models\SponsorshipReceipt;
use App\Modules\Events\Models\SponsorshipTier;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Partners\Models\Partner;
use App\Support\DomainError;
use App\Support\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Tingkat sponsor, komitmen, penerimaan, imbal balik, dan perjanjian. Uang tetap lewat invoice dan payment. */
class Sponsorships
{
    public function __construct(private readonly EventMoney $money, private readonly IssueInvoice $invoices) {}

    public function saveTier(User $user, Event $event, ?SponsorshipTier $tier, array $data): SponsorshipTier
    {
        return DB::transaction(function () use ($user, $event, $tier, $data) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->assertNotCancelled($event);
            $tier = $tier === null ? new SponsorshipTier(['event_id' => $event->id])
                : SponsorshipTier::query()->lockForUpdate()->findOrFail($tier->id);
            $before = $tier->exists ? $tier->attributesToArray() : null;
            $used = $tier->exists && Sponsorship::query()->where('tier_id', $tier->id)->exists();
            $tier->fill($data);
            // Semua sponsor diperlakukan sama: isi tingkat tidak berubah setelah ditawarkan.
            if ($used && $tier->isDirty(['name', 'min_amount', 'benefits'])) {
                throw new DomainError('tier_locked', 'Tingkat ini sudah ditawarkan; hanya kuotanya yang bisa diubah.', 409);
            }
            if ($tier->quota < (int) $tier->slots_taken) {
                throw new DomainError('quota_below_taken', 'Kuota tidak boleh di bawah jumlah sponsor yang disepakati.', 409);
            }
            $tier->save();
            AuditLog::record($user, $before === null ? 'sponsorship_tier.created' : 'sponsorship_tier.updated', $tier, $event->organization_id, $before);

            return $tier->refresh();
        });
    }

    public function deleteTier(User $user, SponsorshipTier $tier): void
    {
        DB::transaction(function () use ($user, $tier) {
            $tier = SponsorshipTier::query()->lockForUpdate()->findOrFail($tier->id);
            if (Sponsorship::query()->where('tier_id', $tier->id)->exists()) {
                throw new DomainError('tier_locked', 'Tingkat yang sudah ditawarkan tidak bisa dihapus.', 409);
            }
            AuditLog::record($user, 'sponsorship_tier.deleted', $tier, $tier->event->organization_id);
            $tier->delete();
        });
    }

    public function record(User $user, Event $event, array $data): Sponsorship
    {
        return DB::transaction(function () use ($user, $event, $data) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $this->assertNotCancelled($event);
            $tier = SponsorshipTier::query()->where('event_id', $event->id)->find($data['tier_id'])
                ?? throw new DomainError('invalid_tier', 'Tingkat sponsor tidak ada di event ini.');
            if ($data['committed_amount'] < $tier->min_amount) {
                throw new DomainError('below_tier_minimum', 'Nilai di bawah minimal tingkat ini.');
            }
            $partner = isset($data['partner_id']) ? (Partner::query()->where('status', '!=', 'dicabut')->find($data['partner_id'])
                ?? throw new DomainError('partner_not_found', 'Mitra tidak ditemukan.')) : null;
            $account = $partner?->owner
                ?? (isset($data['account_email']) ? $this->account($data['account_email']) : null);
            $name = $data['sponsor_name'] ?? $partner?->business_name
                ?? throw new DomainError('sponsor_name_required', 'Tulis nama sponsor.');

            $sponsorship = Sponsorship::query()->create([
                'event_id' => $event->id, 'organization_id' => $event->organization_id, 'tier_id' => $tier->id,
                'partner_id' => $partner?->id, 'sponsor_user_id' => $account?->id, 'sponsor_name' => $name,
                'sponsor_email' => $data['sponsor_email'] ?? null, 'kind' => $data['kind'],
                'committed_amount' => $data['committed_amount'],
                'surplus_transfer_allowed' => $data['surplus_transfer_allowed'] ?? true,
                'linked_by' => $account ? $user->id : null, 'linked_at' => $account ? now() : null,
                'recorded_by' => $user->id,
            ])->refresh();
            AuditLog::record($user, 'sponsorship.recorded', $sponsorship, $event->organization_id);

            return $sponsorship;
        });
    }

    /** Disepakati: kuota tingkat terpakai dan imbal balik yang dijanjikan dicatat. */
    public function agree(User $user, Sponsorship $sponsorship): Sponsorship
    {
        return DB::transaction(function () use ($user, $sponsorship) {
            $sponsorship = Sponsorship::query()->lockForUpdate()->findOrFail($sponsorship->id);
            if ($sponsorship->status !== 'penawaran') {
                throw new DomainError('invalid_transition', 'Sponsorship ini tidak sedang berupa penawaran.', 409);
            }
            if ($sponsorship->recorded_by === $user->id) {
                throw new DomainError('self_approval', 'Penawaran yang Anda catat harus disetujui orang lain.', 403);
            }
            $tier = SponsorshipTier::query()->lockForUpdate()->findOrFail($sponsorship->tier_id);
            if ($tier->slots_taken >= $tier->quota) {
                throw new DomainError('tier_full', 'Kuota tingkat ini sudah penuh.', 409);
            }
            $tier->increment('slots_taken');
            foreach ($tier->benefits as $benefit) {
                $item = SponsorshipDeliverable::query()->create(['sponsorship_id' => $sponsorship->id, 'description' => $benefit]);
                AuditLog::record($user, 'deliverable.promised', $item, $sponsorship->organization_id);
            }
            $before = $sponsorship->attributesToArray();
            $sponsorship->update(['status' => 'disepakati', 'approved_by' => $user->id, 'approved_at' => now()]);
            AuditLog::record($user, 'sponsorship.agreed', $sponsorship, $sponsorship->organization_id, $before);

            return $sponsorship;
        });
    }

    public function cancel(User $user, Sponsorship $sponsorship, string $reason): Sponsorship
    {
        return DB::transaction(function () use ($user, $sponsorship, $reason) {
            Invoice::query()->where('purpose', InvoicePurpose::Sponsorship)->where('reference_id', $sponsorship->id)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            if ($sponsorship->refresh()->status === 'batal') {
                throw new DomainError('invalid_transition', 'Sponsorship ini sudah batal.', 409);
            }
            $this->money->cancelSponsorship($user, $sponsorship, $reason, 'sponsorship_batal');

            return $sponsorship->refresh();
        });
    }

    public function invoice(User $user, Sponsorship $sponsorship): Invoice
    {
        return DB::transaction(function () use ($user, $sponsorship) {
            $sponsorship = Sponsorship::query()->lockForUpdate()->findOrFail($sponsorship->id);
            if ($sponsorship->kind !== 'dana' || ! in_array($sponsorship->status, ['disepakati', 'ditagih'], true)) {
                throw new DomainError('invalid_transition', 'Hanya sponsorship dana yang sudah disepakati yang bisa ditagih.', 409);
            }
            $account = $sponsorship->event->cash()->where('status', 'aktif')->first()
                ?? throw new DomainError('account_not_set', 'Kas event belum dibuat.', 409);
            if ($sponsorship->status === 'ditagih') {
                throw new DomainError('open_invoice_exists', 'Sponsorship ini sudah ditagih.', 409);
            }
            $invoice = $this->invoices->handle(
                $sponsorship->event->organization, $sponsorship->sponsor_user_id ? User::query()->find($sponsorship->sponsor_user_id) : null,
                InvoicePurpose::Sponsorship, 'sponsorships', $sponsorship->id, "sponsorship-{$sponsorship->id}",
                amount: $sponsorship->committed_amount, actor: $user,
                dueAt: now('Asia/Jakarta')->addDays(RuleSetting::int('invoice.default_due_days'))->endOfDay()->startOfSecond(),
                account: $account, allowsPartial: true,
            );
            $before = $sponsorship->attributesToArray();
            $sponsorship->update(['status' => 'ditagih']);
            AuditLog::record($user, 'sponsorship.invoiced', $sponsorship, $sponsorship->organization_id, $before);

            return $invoice;
        });
    }

    /** Barang atau jasa: dicatat dengan nilai taksiran, tidak pernah masuk buku kas. */
    public function receive(User $user, Sponsorship $sponsorship, array $data, ?UploadedFile $photo): SponsorshipReceipt
    {
        $file = $photo ? PrivateFiles::store($photo, 'sponsor-barang') : null;

        try {
            return DB::transaction(function () use ($user, $sponsorship, $data, $file) {
                $sponsorship = Sponsorship::query()->lockForUpdate()->findOrFail($sponsorship->id);
                if ($sponsorship->kind !== 'barang_jasa' || ! in_array($sponsorship->status, ['disepakati', 'diterima_sebagian'], true)) {
                    throw new DomainError('invalid_transition', 'Penerimaan barang hanya untuk sponsorship barang atau jasa yang disepakati.', 409);
                }
                $received = $sponsorship->received_amount + $data['value'];
                if ($received > $sponsorship->committed_amount) {
                    throw new DomainError('over_commitment', 'Nilai diterima melebihi komitmen.');
                }
                $receipt = SponsorshipReceipt::query()->create([
                    'sponsorship_id' => $sponsorship->id, 'value' => $data['value'], 'description' => $data['description'],
                    'received_on' => $data['received_on'], 'disk' => $file['disk'] ?? null, 'path' => $file['path'] ?? null,
                    'recorded_by' => $user->id,
                ]);
                $before = $sponsorship->attributesToArray();
                $sponsorship->update([
                    'received_amount' => $received,
                    'status' => $received === $sponsorship->committed_amount ? 'lunas' : 'diterima_sebagian',
                ]);
                AuditLog::record($user, 'sponsorship.received', $sponsorship, $sponsorship->organization_id, $before);

                return $receipt;
            });
        } catch (Throwable $e) {
            if ($file !== null) {
                Storage::disk($file['disk'])->delete($file['path']);
            }
            throw $e;
        }
    }

    public function addAgreement(User $user, Sponsorship $sponsorship, UploadedFile $upload): SponsorshipAgreement
    {
        $file = PrivateFiles::store($upload, 'perjanjian-sponsor');
        $agreement = SponsorshipAgreement::query()->create($file + ['sponsorship_id' => $sponsorship->id, 'uploaded_by' => $user->id]);
        AuditLog::record($user, 'sponsorship.agreement_added', $agreement, $sponsorship->organization_id);

        return $agreement;
    }

    public function decideDeliverable(User $user, SponsorshipDeliverable $item, string $status, ?string $note, ?UploadedFile $photo): SponsorshipDeliverable
    {
        $file = $photo ? PrivateFiles::store($photo, 'imbal-balik') : null;

        return DB::transaction(function () use ($user, $item, $status, $note, $file) {
            $item = SponsorshipDeliverable::query()->lockForUpdate()->findOrFail($item->id);
            if ($status === 'dipenuhi' && $file === null && $item->path === null) {
                throw new DomainError('proof_required', 'Unggah foto bukti pemenuhan.');
            }
            if ($status === 'tidak_dipenuhi' && blank($note)) {
                throw new DomainError('note_required', 'Tulis mengapa tidak terpenuhi.');
            }
            $before = $item->attributesToArray();
            $item->update([
                'status' => $status, 'note' => $note, 'decided_by' => $user->id, 'decided_at' => now(),
                'disk' => $file['disk'] ?? $item->disk, 'path' => $file['path'] ?? $item->path,
            ]);
            AuditLog::record($user, 'deliverable.decided', $item, $item->sponsorship->organization_id, $before);

            return $item;
        });
    }

    /** Menghubungkan sponsorship lama ke akun sponsor; tidak pernah otomatis berdasarkan email (keputusan 7A-13). */
    public function linkAccount(User $user, Sponsorship $sponsorship, string $email, ?string $reason): Sponsorship
    {
        return DB::transaction(function () use ($user, $sponsorship, $email, $reason) {
            $sponsorship = Sponsorship::query()->lockForUpdate()->findOrFail($sponsorship->id);
            $account = $this->account($email);
            if ($account->id === $user->id) {
                throw new DomainError('self_link', 'Akun Anda sendiri harus ditautkan orang lain.', 403);
            }
            $differs = $sponsorship->sponsor_email !== null && strcasecmp($sponsorship->sponsor_email, $account->email) !== 0;
            if (($differs || ($sponsorship->sponsor_user_id !== null && $sponsorship->sponsor_user_id !== $account->id)) && blank($reason)) {
                throw new DomainError('reason_required', 'Tulis alasan penautan ini.');
            }
            $before = $sponsorship->attributesToArray();
            $sponsorship->update(['sponsor_user_id' => $account->id, 'linked_by' => $user->id, 'linked_at' => now()]);
            AuditLog::record($user, 'sponsorship.account_linked', $sponsorship, $sponsorship->organization_id, $before + ['reason' => $reason]);

            return $sponsorship;
        });
    }

    public function markNotified(User $user, Sponsorship $sponsorship): Sponsorship
    {
        $before = $sponsorship->attributesToArray();
        $sponsorship->update(['report_notified_at' => now()]);
        AuditLog::record($user, 'sponsorship.report_notified', $sponsorship, $sponsorship->organization_id, $before);

        return $sponsorship;
    }

    /** Salinan bukti transfer yang nomor rekening dan namanya sudah disamarkan, untuk laporan publik. */
    public function addPublicProof(User $user, Sponsorship $sponsorship, int $paymentId, UploadedFile $upload): SponsorshipPublicProof
    {
        $payment = Payment::query()->where('status', PaymentStatus::Verified)->whereHas('invoice', fn ($q) => $q
            ->where('purpose', InvoicePurpose::Sponsorship)->where('reference_id', $sponsorship->id))->find($paymentId)
            ?? throw new DomainError('invalid_payment', 'Pembayaran terverifikasi tidak ditemukan.');
        if (SponsorshipPublicProof::query()->where('payment_id', $payment->id)->exists()) {
            throw new DomainError('proof_already_used', 'Pembayaran ini sudah punya salinan publik.', 409);
        }
        if (! str_starts_with((string) $upload->getMimeType(), 'image/')) {
            throw new DomainError('invalid_document', 'Salinan publik harus gambar.');
        }
        $file = PrivateFiles::store($upload, 'bukti-publik');
        $proof = SponsorshipPublicProof::query()->create([
            'sponsorship_id' => $sponsorship->id, 'payment_id' => $payment->id, 'disk' => $file['disk'],
            'path' => $file['path'], 'uploaded_by' => $user->id,
        ]);
        AuditLog::record($user, 'sponsorship.public_proof_added', $proof, $sponsorship->organization_id);

        return $proof;
    }

    /** Hanya akun yang emailnya sudah dibuktikan. */
    private function account(string $email): User
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->whereNotNull('email_verified_at')->first()
            ?? throw new DomainError('account_not_found', 'Tidak ada akun terverifikasi dengan email itu.');
    }

    private function assertNotCancelled(Event $event): void
    {
        if ($event->status === 'dibatalkan') {
            throw new DomainError('invalid_transition', 'Event ini sudah dibatalkan.', 409);
        }
    }
}
