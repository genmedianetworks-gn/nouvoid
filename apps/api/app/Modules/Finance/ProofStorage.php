<?php

namespace App\Modules\Finance;

use App\Support\DomainError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Bukti transfer: diperiksa isinya, digambar ulang tanpa metadata, disimpan di disk privat. */
class ProofStorage
{
    private const MAX_PIXELS = 24_000_000;

    private const TYPES = [IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_WEBP => ['webp', 'image/webp']];

    /**
     * Hash dihitung dari berkas asli, sebelum digambar ulang.
     *
     * @return array{sha256: string, contents: string, extension: string, mime: string}
     */
    public function prepare(UploadedFile $file): array
    {
        $raw = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($raw);
        if ($info === false || ! isset(self::TYPES[$info[2]])) {
            throw new DomainError('invalid_proof', 'Bukti harus berupa gambar JPEG, PNG, atau WebP.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new DomainError('invalid_proof', 'Ukuran gambar terlalu besar. Kecilkan resolusinya.');
        }

        // Gambar 24 MP butuh sekitar 100 MB saat diurai.
        ini_set('memory_limit', '384M');
        $image = @imagecreatefromstring($raw) ?: throw new DomainError('invalid_proof', 'Gambar rusak dan tidak bisa dibaca.');
        $image = $this->upright($image, $file, $info[2]);
        [$extension, $mime] = self::TYPES[$info[2]];

        ob_start();
        match ($info[2]) {
            IMAGETYPE_JPEG => imagejpeg($image, null, 88),
            IMAGETYPE_PNG => $this->png($image),
            IMAGETYPE_WEBP => imagewebp($image, null, 88),
        };

        return ['sha256' => hash('sha256', $raw), 'contents' => (string) ob_get_clean(), 'extension' => $extension, 'mime' => $mime];
    }

    public function disk(): string
    {
        return config('filesystems.proofs_disk');
    }

    public function put(array $prepared, string $folder = 'payment-proofs'): string
    {
        $path = $folder.'/'.now()->format('Y/m').'/'.Str::uuid().'.'.$prepared['extension'];
        if (! Storage::disk($this->disk())->put($path, $prepared['contents'])) {
            throw new RuntimeException('Bukti gagal disimpan.');
        }

        return $path;
    }

    public function delete(string $path): void
    {
        Storage::disk($this->disk())->delete($path);
    }

    private function png(\GdImage $image): void
    {
        imagesavealpha($image, true);
        imagepng($image);
    }

    /** Foto ponsel menyimpan arah di EXIF, yang hilang saat digambar ulang. */
    private function upright(\GdImage $image, UploadedFile $file, int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $image;
        }
        $angle = match ((int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1)) {
            3 => 180, 6 => 270, 8 => 90, default => 0,
        };

        return $angle === 0 ? $image : imagerotate($image, $angle, 0);
    }
}
