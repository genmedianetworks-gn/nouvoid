<?php

namespace App\Modules\Identity\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Actions\AccountCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Akun publik. Akun baru tidak membawa keanggotaan atau izin apa pun. */
class AccountController extends Controller
{
    public function __construct(private readonly AccountCodes $codes) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'privacy_accepted' => ['required', 'accepted'],
        ]);
        $this->codes->register($data['name'], $data['email'], $data['password']);

        return $this->sent();
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $this->withCode($request);

        return $this->token($this->codes->verify($data['email'], $data['code']), $data['device_name'], 201);
    }

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $this->codes->forgot($data['email']);

        return $this->sent();
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $this->withCode($request, ['password' => ['required', 'string', 'min:8', 'max:255']]);

        return $this->token($this->codes->reset($data['email'], $data['code'], $data['password']), $data['device_name']);
    }

    private function withCode(Request $request, array $extra = []): array
    {
        return $request->validate($extra + [
            'email' => ['required', 'string', 'email', 'max:255'],
            'code' => ['required', 'string', 'digits:6'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);
    }

    private function sent(): JsonResponse
    {
        return response()->json(['data' => ['message' => 'Bila bisa diproses, email berisi langkah berikutnya sudah dikirim.']], 202);
    }

    private function token(User $user, string $device, int $status = 200): JsonResponse
    {
        $expiresAt = now()->addDays(AuthController::TOKEN_DAYS);

        return response()->json(['data' => [
            'token' => $user->createToken($device, ['*'], $expiresAt)->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ]], $status);
    }
}
