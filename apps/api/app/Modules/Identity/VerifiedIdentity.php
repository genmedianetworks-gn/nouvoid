<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Enums\IdentityProvider;

/** Identitas yang tokennya sudah diverifikasi server. Jangan diisi langsung dari input client. */
final readonly class VerifiedIdentity
{
    public function __construct(
        public IdentityProvider $provider,
        public string $providerUserId,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name,
    ) {}
}
