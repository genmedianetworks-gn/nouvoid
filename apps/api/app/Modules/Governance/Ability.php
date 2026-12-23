<?php

namespace App\Modules\Governance;

/**
 * Hal terbatas yang dibuka untuk pengurus sementara di luar izin role. Hak baru untuk pengurus sementara
 * cukup ditambahkan di sini dan di InterimRights::ABILITIES.
 */
enum Ability: string
{
    case ViewBook = 'view_book';
    case PayApprovedExpense = 'pay_approved_expense';
    case ShipPaidOrder = 'ship_paid_order';
    // Keputusan 7A-12: kewajiban lama event berbayar dan uang masuk dari sponsor tanpa akun.
    case RecordEventRefund = 'record_event_refund';
    case UploadSponsorProof = 'upload_sponsor_proof';
}
