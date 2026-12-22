<?php

namespace App\Modules\Governance\Console;

use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\SystemAdmin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Satu-satunya jalan memberi hak admin sistem; sengaja tidak ada endpoint-nya. */
class GrantAdmin extends Command
{
    protected $signature = 'governance:grant-admin {email} {--revoke : Cabut hak admin}';

    protected $description = 'Menunjuk atau mencabut admin sistem';

    public function handle(): int
    {
        $user = User::findByEmail($this->argument('email'));
        if (! $user) {
            $this->error('Akun tidak ditemukan.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user) {
            $revoke = (bool) $this->option('revoke');
            $admin = SystemAdmin::query()->firstOrNew(['user_id' => $user->id]);
            if (! $admin->exists && $revoke) {
                return;
            }
            $before = $admin->exists ? $admin->attributesToArray() : null;
            $admin->fill($revoke ? ['revoked_at' => now()] : ['granted_at' => now(), 'revoked_at' => null])->save();
            AuditLog::record(null, $revoke ? 'admin.revoked' : 'admin.granted', $admin, null, $before);
        });

        $this->info('Selesai.');

        return self::SUCCESS;
    }
}
