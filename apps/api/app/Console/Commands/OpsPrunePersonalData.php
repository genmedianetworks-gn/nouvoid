<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Retensi selain data tamu dan KTP (yang punya perintah sendiri). Aman diulang. */
class OpsPrunePersonalData extends Command
{
    protected $signature = 'ops:prune-personal-data';

    protected $description = 'Hapus nomor HP dan alamat pesanan lama serta catatan kunjungan mitra lama';

    public function handle(): int
    {
        $limit = now()->subDays(config('ops.retention.order_address_days'));
        $orders = DB::table('orders')->whereIn('status', ['selesai', 'batal'])->where('recipient_phone', '!=', '[dihapus]')
            ->whereRaw('coalesce(completed_at, updated_at) <= ?', [$limit])
            ->update(['recipient_phone' => '[dihapus]', 'address' => DB::raw("case when address is null then null else '[dihapus]' end"), 'updated_at' => now()]);

        // Sedikit lebih longgar dari batas trigger supaya tidak pernah ditolak.
        $views = DB::table('partner_events')->whereIn('type', ['lihat_profil', 'lihat_listing'])
            ->where('occurred_on', '<', now()->subMonthsNoOverflow(config('ops.retention.partner_event_months'))->subDays(2)->toDateString())
            ->delete();

        $this->info("{$orders} pesanan dan {$views} catatan kunjungan dibersihkan.");

        return self::SUCCESS;
    }
}
