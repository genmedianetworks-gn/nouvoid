<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Data contoh untuk UAT di staging, tidak pernah di produksi. Tiap akun contoh diberi alamat
 * turunan dari STAGING_TESTER_EMAIL (nama+peran@domain) dan password acak yang tidak disimpan:
 * penguji membuat passwordnya sendiri lewat "lupa password".
 */
class StagingDemoSeeder extends LocalDemoSeeder
{
    public function run(): void
    {
        if (! $this->allowed()) {
            return;
        }
        $base = (string) config('ops.staging_tester_email');
        if (! filter_var($base, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Isi STAGING_TESTER_EMAIL dengan alamat penguji sebelum seed staging.');
        }
        if (User::query()->exists()) {
            throw new RuntimeException('Database sudah berisi akun. Seed staging hanya untuk database kosong.');
        }

        $this->call([NationalOrganizationSeeder::class, RoleSeeder::class]);
        parent::run();

        [$name, $domain] = explode('@', $base);
        User::query()->where('email', 'like', '%@example.test')->get()->each(function (User $user) use ($name, $domain) {
            $role = Str::before($user->email, '@');
            $user->forceFill(['email' => "{$name}+{$role}@{$domain}", 'password' => Str::random(40)])->save();
        });
    }

    protected function allowed(): bool
    {
        return app()->environment('staging');
    }
}
