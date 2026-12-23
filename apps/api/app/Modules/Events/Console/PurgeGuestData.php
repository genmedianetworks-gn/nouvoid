<?php

namespace App\Modules\Events\Console;

use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\PrizeDraw;
use App\Modules\Events\Names;
use App\Modules\Finance\Models\RuleSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Nama dan nomor HP peserta umum dihapus sekian hari setelah event selesai atau batal. */
class PurgeGuestData extends Command
{
    protected $signature = 'events:purge-guest-data';

    protected $description = 'Hapus data pribadi peserta umum yang masa simpannya habis';

    public function handle(): int
    {
        $limit = now()->subDays(RuleSetting::int('events.guest_retention_days'));
        $due = fn () => EventRegistration::query()->whereNull('member_profile_id')->whereNull('purged_at')
            ->whereHas('event', fn ($q) => $q->whereRaw('coalesce(closed_at, ends_at) <= ?', [$limit]));
        $count = DB::transaction(function () use ($due) {
            // Tamu yang pernah diundi: nama tersamarnya pun dihapus; riwayat undian hanya menyimpan id.
            $due()->whereIn('id', PrizeDraw::query()->select('winner_registration_id'))->update(['display_name' => Names::PURGED]);

            return $due()->update(['guest_name' => null, 'phone' => null, 'phone_hash' => null, 'phone_last4' => null,
                'recipient_name' => null, 'recipient_phone' => null, 'address' => null,
                // Sidik nama+nomor bisa ditebak, jadi ikut dihapus.
                'request_fingerprint' => str_repeat('0', 64), 'purged_at' => now(), 'updated_at' => now()]);
        });

        $this->info("{$count} pendaftaran dibersihkan.");

        return self::SUCCESS;
    }
}
