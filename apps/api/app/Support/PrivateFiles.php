<?php

namespace App\Support;

use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Finance\ProofStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Berkas legalitas dan bukti: PDF atau gambar, disimpan privat, dibaca hanya lewat tautan sementara. */
final class PrivateFiles
{
    public const MAX_KB = 10240;

    private const TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** @return array{disk: string, path: string, mime: string, size_bytes: int, sha256: string} */
    public static function store(UploadedFile $file, string $folder): array
    {
        // Jenis dibaca dari isi berkas, bukan dari nama atau kiriman client.
        $mime = (string) $file->getMimeType();
        if (! isset(self::TYPES[$mime]) || $file->getSize() > self::MAX_KB * 1024) {
            throw new DomainError('invalid_document', 'Berkas harus PDF atau gambar JPEG, PNG, WebP, maksimum 10 MB.');
        }

        $disk = config('filesystems.documents_disk');
        $path = $folder.'/'.now()->format('Y/m').'/'.Str::uuid().'.'.self::TYPES[$mime];
        // Gambar ditulis ulang supaya EXIF (lokasi, perangkat) tidak ikut tersimpan; sidik tetap dari kiriman asli.
        $clean = $mime === 'application/pdf' ? null : app(ProofStorage::class)->prepare($file)['contents'];
        $stored = $clean === null
            ? Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path))
            : Storage::disk($disk)->put($path, $clean);
        if (! $stored) {
            throw new RuntimeException('Berkas gagal disimpan.');
        }

        return [
            'disk' => $disk, 'path' => $path, 'mime' => $mime, 'size_bytes' => $clean === null ? $file->getSize() : strlen($clean),
            'sha256' => hash_file('sha256', $file->getRealPath()),
        ];
    }

    /** Panggil hanya setelah pemiliknya diotorisasi. @return array{url: string, expires_at: string} */
    public static function temporaryUrl(string $disk, string $path): array
    {
        $expires = now()->addMinutes(RuleSetting::int('payment_proof.url_ttl_minutes'));

        return [
            'url' => Storage::disk($disk)->temporaryUrl($path, $expires),
            'expires_at' => $expires->setTimezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
