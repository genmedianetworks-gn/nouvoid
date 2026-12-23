<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentProof;
use App\Modules\Finance\ProofStorage;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

class SubmitPayment
{
    public function __construct(private readonly ProofStorage $storage) {}

    /**
     * Berkas yang sama untuk invoice yang masih menunggu mengembalikan payment yang ada,
     * sehingga kirim ulang karena sinyal buruk tidak menggandakan.
     *
     * $late hanya untuk bukti pembayaran pesanan yang sudah batal; uangnya akan dikembalikan.
     *
     * @param  array{amount: int, transferred_on: string, bank_reference?: ?string}  $data
     */
    public function handle(User $user, Invoice $invoice, UploadedFile $file, array $data, bool $late = false): Payment
    {
        $prepared = $this->storage->prepare($file);
        $stored = null;

        try {
            return DB::transaction(function () use ($user, $invoice, $data, $prepared, $late, &$stored) {
                $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
                $proof = PaymentProof::query()->where('sha256', $prepared['sha256'])->first();

                if ($pending = $invoice->payments()->where('status', PaymentStatus::Pending)->first()) {
                    if ($proof !== null && $pending->proof_id === $proof->id) {
                        return $pending;
                    }
                    throw new DomainError('payment_pending_exists', 'Masih ada pembayaran yang menunggu verifikasi.', 409);
                }
                if (! $late && ! $invoice->isPayable()) {
                    throw new DomainError('invoice_not_payable', 'Tagihan ini tidak bisa dibayar lagi.', 409);
                }
                if (! $late && ! $invoice->allows_partial && $data['amount'] < $invoice->outstanding()) {
                    throw new DomainError('partial_not_allowed', 'Tagihan ini harus dibayar penuh.');
                }
                // Uang event tidak punya aturan pengembalian lebih bayar, jadi ditolak sejak unggah.
                if (! $late && $invoice->purpose->isEventMoney() && $data['amount'] > $invoice->outstanding()) {
                    throw new DomainError('overpayment_not_allowed', 'Nominal melebihi sisa tagihan.');
                }
                if ($proof !== null && $proof->invoice_id !== $invoice->id) {
                    throw $this->proofUsed();
                }

                if ($proof === null) {
                    $stored = $this->storage->put($prepared);
                    $proof = PaymentProof::query()->create([
                        'invoice_id' => $invoice->id, 'sha256' => $prepared['sha256'], 'disk' => $this->storage->disk(),
                        'path' => $stored, 'mime' => $prepared['mime'], 'size' => strlen($prepared['contents']),
                        'uploaded_by' => $user->id,
                    ]);
                }

                $payment = Payment::query()->create([
                    'invoice_id' => $invoice->id, 'proof_id' => $proof->id, 'amount' => $data['amount'],
                    'transferred_on' => $data['transferred_on'], 'bank_reference' => $data['bank_reference'] ?? null,
                    'status' => PaymentStatus::Pending, 'submitted_by' => $user->id,
                ])->refresh();
                AuditLog::record($user, 'payment.submitted', $payment, $invoice->organization_id);
                $payment->wasRecentlyCreated = true;

                return $payment;
            });
        } catch (Throwable $e) {
            if ($stored !== null) {
                $this->storage->delete($stored);
            }
            // Dua invoice mengunggah berkas yang sama bersamaan: database yang menolak.
            if ($e instanceof UniqueConstraintViolationException && str_contains($e->getMessage(), 'sha256')) {
                throw $this->proofUsed();
            }
            throw $e;
        }
    }

    private function proofUsed(): DomainError
    {
        return new DomainError('proof_already_used', 'Bukti ini sudah dipakai untuk tagihan lain.', 409);
    }
}
