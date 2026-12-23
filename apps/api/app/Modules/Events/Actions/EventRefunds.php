<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\EventRefund;
use App\Modules\Finance\InvoiceAccess;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\Payment;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Dicatat bendahara setelah uang ditransfer balik: entri pembalik, entri lama tidak diubah. */
class EventRefunds
{
    private const REASONS = [
        'event_batal' => 'Event dibatalkan penyelenggara.',
        'sponsorship_batal' => 'Sponsorship dibatalkan.',
        'terlambat' => 'Pembayaran terlambat.',
    ];

    public function __construct(private readonly Ledger $ledger, private readonly InvoiceAccess $invoices) {}

    /** @param  array{amount?: int, bank_reference?: ?string, refunded_on?: ?string, note?: ?string}  $data */
    public function record(User $treasurer, EventRefund $refund, array $data): EventRefund
    {
        return DB::transaction(function () use ($treasurer, $refund, $data) {
            $refund = EventRefund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($refund->status !== 'menunggu') {
                throw new DomainError('already_refunded', 'Pengembalian ini sudah dicatat.', 409);
            }
            $payment = Payment::query()->findOrFail($refund->payment_id);
            if ($this->invoices->isPayer($treasurer, $payment->invoice)) {
                throw new DomainError('self_verification', 'Pengembalian untuk diri sendiri harus dicatat orang lain.', 403);
            }

            // Tiket selalu penuh; dana sponsor boleh dikurangi sesuai perjanjian (keputusan 7A-7).
            $amount = $data['amount'] ?? $refund->amount;
            if ($amount > $refund->amount || ($refund->registration_id !== null && $amount !== $refund->amount)) {
                throw new DomainError('invalid_amount', 'Nilai pengembalian tidak sesuai.');
            }
            if ($amount < $refund->amount && blank($data['note'] ?? null)) {
                throw new DomainError('note_required', 'Tulis alasan pengurangan sesuai perjanjian.');
            }
            if ($amount > 0 && (blank($data['bank_reference'] ?? null) || blank($data['refunded_on'] ?? null))) {
                throw new DomainError('transfer_details_required', 'Isi referensi bank dan tanggal transfer.');
            }

            $before = $refund->attributesToArray();
            $refund->update([
                'amount' => $amount, 'status' => $amount > 0 ? 'dikembalikan' : 'tidak_dikembalikan',
                'bank_reference' => $amount > 0 ? $data['bank_reference'] : null,
                'refunded_on' => $amount > 0 ? $data['refunded_on'] : null,
                'refunded_by' => $treasurer->id, 'note' => $data['note'] ?? null,
            ]);
            AuditLog::record($treasurer, 'event_refund.recorded', $refund, $refund->organization_id, $before);

            if ($amount > 0) {
                // Entri barang paket tidak pernah dibalik; pengembalian hanya atas entri tiket atau sponsor.
                $origin = LedgerEntry::query()->where('payment_id', $refund->payment_id)->where('kind', 'pembayaran')
                    ->where('category', '!=', 'merchandise')->firstOrFail();
                $this->ledger->post([
                    'financial_account_id' => $origin->financial_account_id, 'entry_date' => EffectivePermissions::today(),
                    'direction' => 'keluar', 'amount' => $amount, 'kind' => 'pembalik', 'category' => $origin->category,
                    'description' => "Pengembalian dana {$payment->invoice->number}", 'reverses_entry_id' => $origin->id,
                    'reason' => self::REASONS[$refund->cause], 'event_refund_id' => $refund->id,
                ], $treasurer);
                $refund->registration?->update(['status' => 'dikembalikan']);
            }

            return $refund;
        });
    }
}
