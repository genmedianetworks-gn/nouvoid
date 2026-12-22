<?php

namespace App\Support;

use RuntimeException;

/** Pelanggaran aturan domain. Dirender sebagai {code,message,errors}. */
class DomainError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
