<?php

namespace App\Modules\Identity\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    public const TOKEN_DAYS = 7;

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::findByEmail($request->string('email'));
        $password = $request->string('password')->toString();

        if ($user?->password === null) {
            // Satu kerja bcrypt juga di sini, agar waktu respons tidak membedakan akun yang ada.
            Hash::make($password);
            $valid = false;
        } else {
            $valid = Hash::check($password, $user->password);
        }

        if (! $valid) {
            Log::info('login gagal', ['user_id' => $user?->id, 'ip' => $request->ip()]);
            throw new DomainError('invalid_credentials', 'Email atau password salah.');
        }

        $expiresAt = now()->addDays(self::TOKEN_DAYS);
        $token = $user->createToken($request->string('device_name'), ['*'], $expiresAt);

        return response()->json(['data' => [
            'token' => $token->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ]]);
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    /** Keluar dari semua perangkat, termasuk yang sedang dipakai. */
    public function logoutAll(Request $request): Response
    {
        $user = $request->user();
        $user->tokens()->delete();
        AuditLog::record($user, 'account.tokens_revoked', $user);

        return response()->noContent();
    }

    /** Sesi di perangkat lain dicabut; perangkat ini tetap masuk. */
    public function changePassword(Request $request): Response
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'different:current_password'],
        ]);
        $user = $request->user();
        if ($user->password === null || ! Hash::check($data['current_password'], $user->password)) {
            throw new DomainError('invalid_credentials', 'Password lama salah.');
        }
        $user->password = $data['password'];
        $user->save();
        $current = $user->currentAccessToken();
        $user->tokens()->whereKeyNot($current->getKey())->delete();
        AuditLog::record($user, 'account.password_changed', $user);

        return response()->noContent();
    }
}
