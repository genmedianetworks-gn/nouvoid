<?php

namespace App\Modules\Identity\Actions;

use App\Models\User;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\Models\MemberRegistration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Hal yang harus selesai dulu sebelum akun boleh dihapus. Diperiksa saat mengajukan dan saat menghapus. */
class DeletionBlockers
{
    /** @return list<string> */
    public function for(User $user): array
    {
        $member = $user->memberProfile()->value('id');
        $mine = fn (Builder $q) => $q->where('i.payer_user_id', $user->id)
            ->when($member, fn (Builder $w) => $w->orWhere('i.payer_member_profile_id', $member));

        $checks = [
            'Anda masih tercatat sebagai pengurus aktif.' => $member && DB::table('board_assignments')
                ->where('member_profile_id', $member)->where('status', 'aktif')->exists(),
            'Akun ini masih admin sistem.' => SystemAdmin::isActive($user),
            'Anda masih panitia atau calon pada pemilihan yang berjalan.' => $member && (
                DB::table('election_committees as c')->join('elections as e', 'e.id', '=', 'c.election_id')
                    ->where('c.member_profile_id', $member)->where('e.status', '!=', 'disahkan')->exists()
                || DB::table('candidates as c')->join('elections as e', 'e.id', '=', 'c.election_id')
                    ->where('c.member_profile_id', $member)->whereNull('c.declined_at')->where('e.status', '!=', 'disahkan')->exists()),
            'Anda pemilih pada pemilihan yang sedang berlangsung. Tunggu sampai pemungutan suara selesai.' => DB::table('election_voters as v')
                ->join('elections as e', 'e.id', '=', 'v.election_id')->where('v.head_user_id', $user->id)->where('e.status', 'voting')->exists(),
            'Ada pengajuan pengeluaran Anda yang belum selesai.' => DB::table('expenses')->where('submitter_user_id', $user->id)
                ->whereIn('status', ['diajukan', 'disetujui'])->exists(),
            'Ada pembayaran Anda yang menunggu verifikasi.' => DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')
                ->where('p.status', 'menunggu_verifikasi')->where($mine)->exists(),
            'Ada pendaftaran yang sudah Anda bayar dan belum diputuskan.' => DB::table('member_registrations as g')
                ->join('invoices as i', 'i.id', '=', 'g.invoice_id')->where('g.user_id', $user->id)
                ->whereIn('g.status', MemberRegistration::OPEN)->where('i.paid_amount', '>', 0)->exists()
                || DB::table('chapter_registrations as g')->join('invoices as i', 'i.id', '=', 'g.invoice_id')->where('g.user_id', $user->id)
                    ->whereIn('g.status', ChapterRegistration::OPEN)->where('i.paid_amount', '>', 0)->exists(),
            'Ada pesanan lunas yang belum Anda terima.' => DB::table('orders')->where('buyer_user_id', $user->id)
                ->whereIn('status', ['dibayar', 'diproses', 'dikirim'])->exists(),
            'Ada tiket lunas untuk event yang belum selesai, atau barang paket yang belum diterima.' => DB::table('event_registrations as r')
                ->join('events as e', 'e.id', '=', 'r.event_id')->where('r.buyer_user_id', $user->id)->whereIn('r.status', ['lunas', 'hadir'])
                ->where(fn (Builder $q) => $q->whereIn('e.status', ['draf', 'dibuka', 'berjalan'])->orWhere('r.goods_status', 'menunggu'))->exists(),
            'Ada pengembalian dana untuk Anda yang belum dicatat.' => DB::table('order_refunds as x')->join('orders as o', 'o.id', '=', 'x.order_id')
                ->where('o.buyer_user_id', $user->id)->where('x.status', 'menunggu')->exists()
                || DB::table('event_refunds as x')->join('payments as p', 'p.id', '=', 'x.payment_id')->join('invoices as i', 'i.id', '=', 'p.invoice_id')
                    ->where('x.status', 'menunggu')->where($mine)->exists(),
            'Anda masih pemilik mitra yang aktif.' => DB::table('partners')->where('owner_user_id', $user->id)->where('status', 'lolos')->exists(),
        ];

        return array_keys(array_filter($checks));
    }
}
