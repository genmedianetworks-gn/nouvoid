<?php

namespace App\Modules\Identity\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    private const TOKEN_DAYS = 7;

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::findByEmail($request->string('email'));
        $password = $request->string('password')->toString();

        // Hash tiruan menyamakan waktu respons saat akun tidak ada atau tanpa password.
        $valid = Hash::check($password, $user?->password ?? Hash::make('tanpa-akun'));

        if (! $user || $user->password === null || ! $valid) {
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
}
