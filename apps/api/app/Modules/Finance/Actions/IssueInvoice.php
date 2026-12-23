<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use App\Support\BillingGate;
use App\Support\DomainError;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya jalan menerbitkan tagihan. Dipanggil server (registrasi, iuran, pesanan),
 * tidak ada endpoint-nya. Panggilan ulang dengan kunci yang sama mengembalikan tagihan yang sama.
 */
class IssueInvoice
{
    /** $amount hanya untuk tagihan tanpa tarif tetap, misalnya total pesanan. */
    public function handle(
        Organization $recipient,
        User|MemberProfile|Organization|null $payer,
        InvoicePurpose $purpose,
        string $referenceType,
        int $referenceId,
        string $idempotencyKey,
        ?int $amount = null,
        ?User $actor = null,
        int $periods = 1,
        ?FeeSchedule $schedule = null,
        ?CarbonInterface $dueAt = null,
        bool $expires = false,
        ?FinancialAccount $account = null,
        bool $allowsPartial = false,
    ): Invoice {
        // Jumlah periode hanya ikut bila lebih dari satu, agar sidik tagihan lama tetap sama.
        $fingerprint = hash('sha256', json_encode([
            $recipient->id, $payer === null ? null : $payer::class, $payer?->id, $purpose->value, $referenceType, $referenceId, $amount,
            ...($periods === 1 ? [] : [$periods]),
        ]));

        if ($existing = $this->replay($idempotencyKey, $fingerprint)) {
            return $existing;
        }

        BillingGate::assertOpen();
        $this->checkParties($recipient, $payer, $purpose);

        try {
            return DB::transaction(function () use ($recipient, $payer, $purpose, $referenceType, $referenceId, $idempotencyKey, $amount, $actor, $fingerprint, $periods, $schedule, $dueAt, $expires, $account, $allowsPartial) {
                // Iuran membawa tarif dan jatuh temponya sendiri: pemilik tarif bisa beda dari penerima.
                $schedule ??= $amount === null ? FeeSchedule::current($recipient, $purpose) : null;
                $total = $amount ?? ($schedule === null ? null : $schedule->amount * $periods);
                if ($total === null) {
                    throw new DomainError('fee_not_set', 'Tarif untuk tagihan ini belum diatur.');
                }
                if ($total < 1) {
                    throw new DomainError('invalid_amount', 'Nominal tagihan harus lebih dari nol.');
                }

                // Kas event ada satu per event, jadi pemanggil menunjuknya langsung.
                $account ??= $purpose->isEventMoney() ? null : FinancialAccount::query()->where('organization_id', $recipient->id)
                    ->where('type', $purpose->accountType())->where('status', 'aktif')->first();
                $account ?? throw new DomainError('account_not_set', 'Organisasi penerima belum punya rekening tujuan.');

                $days = $schedule?->due_days ?? RuleSetting::int('invoice.default_due_days');
                $due = $dueAt ?? now('Asia/Jakarta')->addDays($days)->endOfDay()->startOfSecond();
                $number = DB::scalar("select nextval('invoice_number_seq')");

                $invoice = Invoice::query()->create([
                    'number' => sprintf('INV-%s-%06d', now('Asia/Jakarta')->year, $number),
                    'organization_id' => $recipient->id,
                    'financial_account_id' => $account->id,
                    'bank_name' => $account->bank_name,
                    'account_number' => $account->account_number,
                    'account_holder' => $account->account_holder,
                    'payer_member_profile_id' => $payer instanceof MemberProfile ? $payer->id : null,
                    'payer_organization_id' => $payer instanceof Organization ? $payer->id : null,
                    'payer_user_id' => $payer instanceof User ? $payer->id : null,
                    'purpose' => $purpose,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'fee_schedule_id' => $schedule?->id,
                    'amount' => $total,
                    // Registrasi tidak bisa dicicil.
                    'allows_partial' => $allowsPartial || (! $purpose->isRegistration() && ($schedule?->allows_partial ?? false)),
                    'status' => InvoiceStatus::Issued,
                    'due_at' => $due->utc(),
                    // Tagihan iuran tidak pernah kedaluwarsa.
                    'expires_at' => $expires || ($dueAt === null && $schedule?->expires_unpaid) ? $due : null,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'created_by' => $actor?->id,
                ]);
                AuditLog::record($actor, 'invoice.issued', $invoice, $recipient->id);

                return $invoice->refresh();
            });
        } catch (UniqueConstraintViolationException $e) {
            // Permintaan kembar menang lebih dulu; kalau bukan itu, objek ini sudah punya tagihan terbuka.
            return $this->replay($idempotencyKey, $fingerprint)
                ?? throw new DomainError('open_invoice_exists', 'Objek ini sudah punya tagihan yang belum selesai.', 409);
        }
    }

    private function replay(string $key, string $fingerprint): ?Invoice
    {
        $invoice = Invoice::query()->where('idempotency_key', $key)->first();
        if ($invoice !== null && $invoice->request_fingerprint !== $fingerprint) {
            throw new DomainError('idempotency_key_reused', 'Kunci ini sudah dipakai untuk permintaan lain.', 409);
        }

        return $invoice;
    }

    private function checkParties(Organization $recipient, User|MemberProfile|Organization|null $payer, InvoicePurpose $purpose): void
    {
        $expected = $purpose->payerOrganizationType();
        // Pendaftar, mitra, dan pembeli merchandise membayar atas nama akunnya.
        $payerFits = match (true) {
            $purpose->isEventMoney() => $payer instanceof User || ($payer === null && $purpose === InvoicePurpose::Sponsorship),
            $payer === null => false,
            $payer instanceof User => $purpose->isRegistration() || $purpose->isPartner() || $purpose === InvoicePurpose::Order,
            $purpose->isPartner(), $purpose === InvoicePurpose::Order => false,
            $expected === null => $payer instanceof MemberProfile,
            default => $payer instanceof Organization && $payer->type === $expected,
        };
        // Organisasi membayar ke induknya.
        $parentFits = ! $payer instanceof Organization || $payer->parent_id === $recipient->id;

        if (! $payerFits || ! $parentFits || ! in_array($recipient->type, $purpose->recipientTypes(), true)) {
            throw new DomainError('invalid_parties', 'Pembayar atau penerima tidak sesuai jenis tagihan.');
        }
    }
}
