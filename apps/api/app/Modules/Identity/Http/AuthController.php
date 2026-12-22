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

        if ($user?->password === null) {
            // Satu kerja bcrypt juga di sini, agar waktu respons tidak membedakan akun yang ada.
            Hash::make($password);
            $valid = false;
        } else {
            $valid = Hash::check($password, $user->password);
        }

        if (! $valid) {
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
