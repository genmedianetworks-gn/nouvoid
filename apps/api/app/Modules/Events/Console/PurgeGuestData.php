<?php

namespace App\Modules\Events\Console;

use App\Modules\Events\Models\EventRegistration;
use App\Modules\Finance\Models\RuleSetting;
use Illuminate\Console\Command;

/** Nama dan nomor HP peserta umum dihapus sekian hari setelah event selesai atau batal. */
class PurgeGuestData extends Command
{
    protected $signature = 'events:purge-guest-data';

    protected $description = 'Hapus data pribadi peserta umum yang masa simpannya habis';

    public function handle(): int
    {
        $limit = now()->subDays(RuleSetting::int('events.guest_retention_days'));
        $count = EventRegistration::query()->whereNull('member_profile_id')->whereNull('purged_at')
            ->whereHas('event', fn ($q) => $q->whereRaw('coalesce(closed_at, ends_at) <= ?', [$limit]))
            ->update(['guest_name' => null, 'phone' => null, 'phone_hash' => null, 'phone_last4' => null, 'purged_at' => now(), 'updated_at' => now()]);

        $this->info("{$count} pendaftaran dibersihkan.");

        return self::SUCCESS;
    }
}
