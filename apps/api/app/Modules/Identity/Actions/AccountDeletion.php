<?php

namespace App\Modules\Identity\Actions;

use App\Models\User;
use App\Modules\Commerce\Actions\Holds;
use App\Modules\Commerce\Models\Order;
use App\Modules\Content\MediaStorage;
use App\Modules\Events\Actions\EventMoney;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Finance\Actions\CloseInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Identity\Mail\DeletionScheduledMail;
use App\Modules\Membership\Actions\ReviewChapter;
use App\Modules\Membership\Actions\ReviewMember;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\Models\MemberRegistration;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Hapus akun: diajukan, berlaku setelah 14 hari, bisa dibatalkan. Data pribadi dianonimkan;
 * catatan uang, jabatan, suara, dan keputusan tidak disentuh.
 */
class AccountDeletion
{
    public const WAIT_DAYS = 14;

    public const NAME = 'Akun dihapus';

    private const REMOVED = '[dihapus]';

    public function __construct(
        private readonly DeletionBlockers $blockers,
        private readonly CloseInvoice $invoices,
        private readonly Holds $holds,
        private readonly EventMoney $eventMoney,
        private readonly ReviewMember $members,
        private readonly ReviewChapter $chapters,
        private readonly MediaStorage $media,
    ) {}

    public function schedule(User $user): void
    {
        $when = DB::transaction(function () use ($user) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($user->deletion_scheduled_for !== null) {
                throw new DomainError('deletion_already_requested', 'Penghapusan sudah diajukan.', 409);
            }
            if ($blockers = $this->blockers->for($user)) {
                throw new DomainError('deletion_blocked', implode(' ', $blockers), 409);
            }
            $when = now()->addDays(self::WAIT_DAYS);
            $user->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => $when])->save();
            AuditLog::record($user, 'account.deletion_requested', $user);

            return $when;
        });

        Mail::to($user->email)->queue(new DeletionScheduledMail($when->toImmutable()));
    }

    public function cancel(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($user->deletion_scheduled_for === null || $user->deleted_at !== null) {
                throw new DomainError('deletion_not_requested', 'Tidak ada penghapusan yang menunggu.', 409);
            }
            $user->forceFill(['deletion_requested_at' => null, 'deletion_scheduled_for' => null])->save();
            AuditLog::record($user, 'account.deletion_cancelled', $user);
        });
    }

    /** Dijalankan scheduler. Akun yang punya penahan baru ditunda, dicoba lagi besok. */
    public function runDue(): int
    {
        $done = 0;
        foreach (User::query()->whereNull('deleted_at')->where('deletion_scheduled_for', '<=', now())->pluck('id') as $id) {
            $done += DB::transaction(function () use ($id) {
                $user = User::query()->lockForUpdate()->findOrFail($id);
                if ($user->deletion_scheduled_for === null || $user->deleted_at !== null || $this->blockers->for($user) !== []) {
                    return 0;
                }
                $this->erase($user);

                return 1;
            });
        }

        return $done;
    }

    /** Tagihan pribadi yang belum dibayar sama sekali; dibatalkan pada hari penghapusan. */
    public function openInvoices(User $user): iterable
    {
        $member = $user->memberProfile()->value('id');

        return Invoice::query()->where('status', InvoiceStatus::Issued)->where('purpose', '!=', InvoicePurpose::Sponsorship)
            ->where(fn ($q) => $q->where('payer_user_id', $user->id)->when($member, fn ($w) => $w->orWhere('payer_member_profile_id', $member)))
            ->orderBy('id')->get();
    }

    private function erase(User $user): void
    {
        $this->closeOpenRequests($user);

        $member = $user->memberProfile;
        $email = $user->email;
        $now = now();

        if ($member !== null) {
            if ($member->photo_path !== null) {
                Storage::disk(config('filesystems.media_disk'))->delete($member->photo_path);
            }
            $member->forceFill(['full_name' => self::NAME, 'city' => null, 'photo_path' => null, 'status' => 'nonaktif', 'status_source' => null])->save();
            DB::table('motorcycles')->where('member_profile_id', $member->id)->update([
                'photo_path' => null, 'color' => null, 'modification' => null, 'deleted_at' => $now,
            ]);
            DB::table('org_members')->where('member_profile_id', $member->id)->where('status', 'aktif')
                ->update(['status' => 'keluar', 'left_at' => $now, 'updated_at' => $now]);
            DB::table('membership_renewals')->where('member_profile_id', $member->id)->where('status', 'belum_bayar')
                ->update(['status' => 'kedaluwarsa', 'updated_at' => $now]);
        }

        DB::table('member_registrations')->where('user_id', $user->id)->update(['full_name' => self::NAME, 'city' => self::REMOVED]);
        DB::table('chapter_registrations')->where('user_id', $user->id)->update(['head_full_name' => self::NAME, 'head_city' => self::REMOVED]);
        DB::table('orders')->where('buyer_user_id', $user->id)->whereIn('status', ['selesai', 'batal'])
            ->update(['recipient_phone' => self::REMOVED, 'address' => DB::raw("case when address is null then null else '[dihapus]' end")]);

        $registrations = DB::table('event_registrations')->where(fn ($q) => $q->where('buyer_user_id', $user->id)
            ->when($member, fn ($w) => $w->orWhere('member_profile_id', $member->id)));
        (clone $registrations)->update(['display_name' => self::NAME]);
        (clone $registrations)->whereNotNull('recipient_name')->update(['recipient_name' => null, 'recipient_phone' => null, 'address' => null]);

        DB::table('listings')->where('seller_user_id', $user->id)->update(['whatsapp' => null]);
        DB::table('listings')->where('seller_user_id', $user->id)->where('status', 'aktif')
            ->update(['status' => 'ditutup', 'closed_reason' => 'pemilik', 'closed_at' => $now]);
        DB::table('sponsorships')->where('sponsor_user_id', $user->id)
            ->update(['sponsor_user_id' => null, 'sponsor_email' => null, 'linked_by' => null, 'linked_at' => null]);
        $this->media->removeCommunityUploads($user);

        DB::table('user_blocks')->where('blocker_user_id', $user->id)->orWhere('blocked_user_id', $user->id)->delete();
        DB::table('user_identities')->where('user_id', $user->id)->delete();
        DB::table('account_verifications')->where('email', mb_strtolower($email))->delete();
        DB::table('password_reset_tokens')->where('email', $email)->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->tokens()->delete();

        $user->forceFill([
            'name' => self::NAME, 'email' => "dihapus-{$user->id}@dihapus.invalid", 'password' => null, 'phone' => null,
            'remember_token' => null, 'email_verified_at' => null, 'phone_verified_at' => null,
            'deletion_scheduled_for' => null, 'deleted_at' => $now,
        ])->save();
        AuditLog::record(null, 'account.deleted', $user);
    }

    private function closeOpenRequests(User $user): void
    {
        MemberRegistration::query()->where('user_id', $user->id)->whereIn('status', MemberRegistration::OPEN)->get()
            ->each(fn (MemberRegistration $r) => $this->members->cancel($user, $r));
        ChapterRegistration::query()->where('user_id', $user->id)->whereIn('status', ChapterRegistration::OPEN)->get()
            ->each(fn (ChapterRegistration $r) => $this->chapters->cancel($user, $r));

        foreach ($this->openInvoices($user) as $invoice) {
            // Urutan kunci sama dengan verifikasi: tagihan dulu, baru pesanan atau tiketnya.
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status !== InvoiceStatus::Issued) {
                continue;
            }
            $this->invoices->cancel($invoice, $user);

            if ($invoice->purpose === InvoicePurpose::Order) {
                $order = Order::query()->lockForUpdate()->find($invoice->reference_id);
                if ($order?->status === 'menunggu_bayar') {
                    $this->holds->cancel($order, 'Akun pembeli dihapus.', $user);
                }
            }
            if ($invoice->purpose === InvoicePurpose::Ticket) {
                $ticket = EventRegistration::query()->lockForUpdate()->find($invoice->reference_id);
                if ($ticket?->status === 'menunggu_bayar') {
                    $this->eventMoney->releaseSeat($ticket, $user);
                }
            }
        }
    }
}
