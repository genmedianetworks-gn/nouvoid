<?php

namespace App\Support\Ops;

use App\Support\Logging\Redactor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Kirim error ke Sentry tanpa SDK, supaya isi laporan sepenuhnya di tangan kita: hanya jenis,
 * pesan yang disamarkan, baris kode, dan id permintaan. Tidak ada data pengguna, header, atau isian.
 * Tidak aktif bila SENTRY_DSN kosong.
 */
final class ErrorReporter
{
    public static function send(Throwable $e): void
    {
        $dsn = parse_url((string) config('ops.sentry_dsn'));
        if (! isset($dsn['scheme'], $dsn['host'], $dsn['user'], $dsn['path'])) {
            return;
        }
        $id = str_replace('-', '', (string) Str::uuid());
        $event = [
            'event_id' => $id, 'timestamp' => now()->toIso8601String(), 'platform' => 'php', 'level' => 'error',
            'environment' => app()->environment(), 'tags' => ['app' => 'api', 'request_id' => Context::get('request_id')],
            'exception' => ['values' => [[
                'type' => $e::class,
                // Pesan query memuat nilai yang diikat: kirim SQL dengan tanda tanya saja.
                'value' => $e instanceof QueryException ? "SQLSTATE {$e->getCode()}: {$e->getSql()}" : Redactor::text($e->getMessage()),
                'stacktrace' => ['frames' => array_reverse(array_map(fn (array $f) => [
                    'filename' => str_replace(base_path().DIRECTORY_SEPARATOR, '', $f['file'] ?? '?'), 'lineno' => $f['line'] ?? 0,
                    'function' => $f['function'] ?? '?',
                ], array_slice([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()], 0, 30)))],
            ]]],
        ];
        $url = "{$dsn['scheme']}://{$dsn['host']}".(isset($dsn['port']) ? ":{$dsn['port']}" : '').'/api/'.trim($dsn['path'], '/').'/envelope/';

        rescue(fn () => Http::timeout(2)->withHeaders(['X-Sentry-Auth' => "Sentry sentry_version=7, sentry_key={$dsn['user']}"])
            ->withBody(json_encode(['event_id' => $id])."\n".json_encode(['type' => 'event'])."\n".json_encode($event)."\n", 'application/x-sentry-envelope')
            ->post($url), report: false);
    }
}
