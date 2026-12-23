<?php

namespace App\Modules\Identity\Actions;

use App\Models\User;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Identity\Mail\AccountMail;
use App\Modules\Identity\Models\AccountVerification;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Pendaftaran dan lupa password lewat kode email. Jawaban ke client tidak pernah membedakan
 * email yang sudah terdaftar dari yang belum.
 */
class AccountCodes
{
    public const CONSENT_VERSION = '1';

    private const RESEND_SECONDS = 60;

    private const SENDS_PER_HOUR = 5;

    public function register(string $name, string $email, string $password): void
    {
        $email = Str::lower($email);
        // Di-hash sebelum memeriksa akun, agar waktu jawabnya tidak berbeda jauh.
        $hash = Hash::make($password);

        $this->send($email, 'daftar', User::findByEmail($email) !== null, [
            'name' => $name, 'password' => $hash, 'consent_version' => self::CONSENT_VERSION,
        ]);
    }

    public function forgot(string $email): void
    {
        $email = Str::lower($email);
        if (User::findByEmail($email) !== null) {
            $this->send($email, 'reset', false);
        }
    }

    public function sendDeletionCode(User $user): void
    {
        $this->send(Str::lower($user->email), 'hapus', false);
    }

    public function confirmDeletion(User $user, string $code): void
    {
        $this->redeem(Str::lower($user->email), 'hapus', $code, fn (): User => $user);
    }

    /** Akun baru dibuat di sini, setelah kode benar. */
    public function verify(string $email, string $code): User
    {
        return $this->redeem(Str::lower($email), 'daftar', $code, function (AccountVerification $pending): User {
            if (User::findByEmail($pending->email) !== null) {
                throw $this->invalid();
            }
            $user = new User(['name' => $pending->name, 'email' => $pending->email]);
            // Password sudah di-hash saat mendaftar; cast 'hashed' tidak meng-hash ulang.
            $user->password = $pending->password;
            $user->email_verified_at = now();
            $user->privacy_accepted_at = $pending->created_at;
            $user->privacy_version = $pending->consent_version;
            $user->save();

            return $user;
        });
    }

    public function reset(string $email, string $code, string $password): User
    {
        return $this->redeem(Str::lower($email), 'reset', $code, function (AccountVerification $pending) use ($password): User {
            $user = User::findByEmail($pending->email) ?? throw $this->invalid();
            $user->password = $password;
            $user->email_verified_at ??= now();
            $user->save();
            // Semua sesi lama dicabut.
            $user->tokens()->delete();

            return $user;
        });
    }

    public function prune(): int
    {
        return AccountVerification::query()->where('created_at', '<', now()->subDay())->delete();
    }

    private function send(string $email, string $purpose, bool $taken, array $data = []): void
    {
        $code = DB::transaction(function () use ($email, $purpose, $taken, $data) {
            // Kunci per alamat, sehingga permintaan kembar antre.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ["akun:{$purpose}:{$email}"]);
            $row = AccountVerification::query()->where('email', $email)->where('purpose', $purpose)->first();
            if ($row !== null && $row->created_at->lt(now()->subDay())) {
                $row->delete();
                $row = null;
            }
            $newWindow = $row === null || $row->window_started_at->lte(now()->subHour());
            if ($row !== null && ($row->last_sent_at->gt(now()->subSeconds(self::RESEND_SECONDS))
                || (! $newWindow && $row->send_count >= self::SENDS_PER_HOUR))) {
                return false;
            }

            $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
            $values = ($taken ? ['name' => '-', 'password' => '-', 'consent_version' => self::CONSENT_VERSION] : $data) + [
                'code_hash' => Hash::make($code), 'attempts' => 0,
                'send_count' => $newWindow ? 1 : $row->send_count + 1,
                'window_started_at' => $newWindow ? now() : $row->window_started_at,
                'last_sent_at' => now(), 'expires_at' => now()->addMinutes(RuleSetting::int('auth.code_ttl_minutes')),
            ];
            AccountVerification::query()->updateOrCreate(['email' => $email, 'purpose' => $purpose], $values);

            return $taken ? null : $code;
        });

        if ($code !== false) {
            Mail::to($email)->queue(new AccountMail($code, $purpose));
        }
    }

    /**
     * Percobaan salah tetap tercatat: penghitungnya disimpan sebelum error dilempar.
     *
     * @param  callable(AccountVerification): User  $apply
     */
    private function redeem(string $email, string $purpose, string $code, callable $apply): User
    {
        $result = DB::transaction(function () use ($email, $purpose, $code, $apply) {
            $pending = AccountVerification::query()->where('email', $email)->where('purpose', $purpose)->lockForUpdate()->first();
            if ($pending === null) {
                return $this->invalid();
            }
            if ($pending->expires_at->isPast()) {
                return new DomainError('code_expired', 'Kode sudah kedaluwarsa. Minta kode baru.');
            }
            if ($pending->attempts >= RuleSetting::int('auth.code_max_attempts')) {
                return new DomainError('too_many_attempts', 'Terlalu banyak percobaan. Minta kode baru.');
            }
            if (! Hash::check($code, $pending->code_hash)) {
                $pending->increment('attempts');

                return $this->invalid();
            }
            $user = $apply($pending);
            $pending->delete();

            return $user;
        });

        return $result instanceof DomainError ? throw $result : $result;
    }

    private function invalid(): DomainError
    {
        return new DomainError('invalid_code', 'Kode salah atau tidak berlaku.');
    }
}
