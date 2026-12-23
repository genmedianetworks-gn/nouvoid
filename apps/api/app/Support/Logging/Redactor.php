<?php

namespace App\Support\Logging;

use Illuminate\Database\QueryException;
use Illuminate\Log\Logger;
use Monolog\LogRecord;
use Throwable;

/**
 * Menyaring kata sandi, kode, token, nomor rekening dan telepon, alamat, serta nilai query
 * sebelum ditulis ke log. Dipasang lewat `tap` pada channel log aplikasi.
 */
class Redactor
{
    private const MASK = '[disamarkan]';

    private const KEYS = '/password|passwd|secret|token|authorization|cookie|code|otp|account_number|bank_reference|address|phone|nik|recipient|email|proof_contents/i';

    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(fn (LogRecord $record) => $record->with(
            message: self::text($record->message),
            context: self::clean($record->context),
            extra: self::clean($record->extra),
        ));
    }

    /** @param  array<array-key, mixed>  $data */
    public static function clean(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = match (true) {
                $value instanceof Throwable => self::throwable($value),
                is_string($key) && preg_match(self::KEYS, $key) === 1 && $value !== null => self::MASK,
                is_array($value) => self::clean($value),
                is_string($value) => self::text($value),
                is_object($value) => $value::class,
                default => $value,
            };
        }

        return $data;
    }

    public static function text(string $text): string
    {
        return preg_replace([
            '/Bearer\s+[A-Za-z0-9|._\-]+/i',
            '/\b\d+\|[A-Za-z0-9]{30,}/',
            '/\b(kode[^:\n]{0,40}:\s*)\d{4,8}\b/i',
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
            '/(?<![\w.\-])(\+?\d[\d \-]{7,18}\d)(?![\w.\-])/',
        ], [
            'Bearer '.self::MASK,
            self::MASK,
            '$1'.self::MASK,
            self::MASK,
            self::MASK,
        ], $text) ?? self::MASK;
    }

    /** Pesan error query memuat nilai yang diikat, jadi hanya SQL dengan tanda tanya yang dicatat. */
    private static function throwable(Throwable $e): array
    {
        $message = $e instanceof QueryException
            ? "SQLSTATE {$e->getCode()} pada query: {$e->getSql()}"
            : self::text($e->getMessage());

        return [
            'class' => $e::class,
            'message' => $message,
            'at' => $e->getFile().':'.$e->getLine(),
            // Jejak tanpa argumen fungsi.
            'trace' => array_map(
                fn (array $frame) => ($frame['file'] ?? '?').':'.($frame['line'] ?? 0),
                array_slice($e->getTrace(), 0, 30),
            ),
        ];
    }
}
