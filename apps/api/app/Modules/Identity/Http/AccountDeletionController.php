<?php

namespace App\Modules\Identity\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Actions\AccountCodes;
use App\Modules\Identity\Actions\AccountDeletion;
use App\Modules\Identity\Actions\DeletionBlockers;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

class AccountDeletionController extends Controller
{
    /** Status, penahan, dan tagihan yang akan dibatalkan; ditampilkan sebelum pengguna mengajukan. */
    public function show(Request $request, AccountDeletion $deletion, DeletionBlockers $blockers): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'scheduled_for' => $user->deletion_scheduled_for?->setTimezone('Asia/Jakarta')->toIso8601String(),
            'wait_days' => AccountDeletion::WAIT_DAYS,
            'blockers' => $blockers->for($user),
            'invoices' => collect($deletion->openInvoices($user))->map(fn ($i) => ['number' => $i->number, 'amount' => $i->amount])->values(),
        ]]);
    }

    public function code(Request $request, AccountCodes $codes): Response
    {
        $this->requirePassword($request);
        $codes->sendDeletionCode($request->user());

        return response()->noContent();
    }

    public function store(Request $request, AccountCodes $codes, AccountDeletion $deletion): Response
    {
        $this->requirePassword($request);
        $data = $request->validate(['code' => ['required', 'string', 'size:6']]);
        $codes->confirmDeletion($request->user(), $data['code']);
        $deletion->schedule($request->user());

        return response()->noContent();
    }

    public function destroy(Request $request, AccountDeletion $deletion): Response
    {
        $deletion->cancel($request->user());

        return response()->noContent();
    }

    private function requirePassword(Request $request): void
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:255']]);
        /** @var User $user */
        $user = $request->user();
        if ($user->password === null || ! Hash::check($data['password'], $user->password)) {
            throw new DomainError('invalid_credentials', 'Password salah.');
        }
    }
}
