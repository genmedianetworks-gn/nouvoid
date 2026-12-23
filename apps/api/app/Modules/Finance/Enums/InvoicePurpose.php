<?php

namespace App\Modules\Finance\Enums;

use App\Modules\Organization\Enums\OrganizationType;

/** Jenis tagihan menurut dokumen sumber. Harus sama dengan check constraint. */
enum InvoicePurpose: string
{
    case MemberRegistration = 'registrasi_member';
    case ChapterRegistration = 'registrasi_chapter';
    case Renewal = 'perpanjangan';
    case ChapterAnnualDue = 'iuran_tahunan_chapter';
    case RegionalMonthlyDue = 'iuran_bulanan_regional';
    case PartnerSubscription = 'langganan_mitra';
    case Order = 'pesanan';
    case PartnerService = 'layanan_mitra';
    case Sponsorship = 'sponsorship';
    case Ticket = 'tiket_event';

    /** Tingkat organisasi yang boleh menjadi pembayar; null berarti pembayarnya anggota. */
    public function payerOrganizationType(): ?OrganizationType
    {
        return match ($this) {
            self::ChapterRegistration, self::ChapterAnnualDue => OrganizationType::Chapter,
            self::RegionalMonthlyDue => OrganizationType::Regional,
            default => null,
        };
    }

    /** @return list<OrganizationType> */
    public function recipientTypes(): array
    {
        return match ($this) {
            self::MemberRegistration, self::Renewal => [OrganizationType::Chapter, OrganizationType::National],
            self::ChapterRegistration, self::ChapterAnnualDue => [OrganizationType::Regional],
            self::RegionalMonthlyDue, self::PartnerSubscription, self::PartnerService => [OrganizationType::National],
            self::Order, self::Sponsorship, self::Ticket => OrganizationType::cases(),
        };
    }

    public function isRegistration(): bool
    {
        return $this === self::MemberRegistration || $this === self::ChapterRegistration;
    }

    /** Tagihan mitra dibayar atas nama akun, anggota maupun bukan. */
    public function isPartner(): bool
    {
        return $this === self::PartnerSubscription || $this === self::PartnerService;
    }

    public function accountType(): string
    {
        return match ($this) {
            self::Order => 'merchandise',
            self::Sponsorship, self::Ticket => 'event',
            default => 'umum',
        };
    }

    /** Uang event: masuk ke kas event, dan pemeriksanya bendahara penyelenggara. */
    public function isEventMoney(): bool
    {
        return $this === self::Sponsorship || $this === self::Ticket;
    }
}
