<?php

namespace App\Modules\Content;

use App\Models\User;
use App\Modules\Content\Models\Media;
use App\Modules\Finance\Models\RuleSetting;
use App\Support\DomainError;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Foto digambar ulang di server (metadata dan lokasi hilang), disimpan privat, dibaca lewat URL sementara. */
class MediaStorage
{
    private const MAX_PIXELS = 24_000_000;

    private const SIZES = ['thumb' => 320, 'medium' => 800, 'full' => 1600];

    private const TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    public function store(User $user, UploadedFile $file, ?string $alt): Media
    {
        $source = $this->decode($file);
        $folder = 'media/'.now()->format('Y/m').'/'.Str::uuid();
        $variants = [];

        foreach (self::SIZES as $name => $limit) {
            $scale = min(1, $limit / max(imagesx($source), imagesy($source)));
            $width = max(1, (int) round(imagesx($source) * $scale));
            $height = max(1, (int) round(imagesy($source) * $scale));
            $image = imagecreatetruecolor($width, $height);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

            ob_start();
            imagewebp($image, null, 82);
            $contents = (string) ob_get_clean();
            $path = "{$folder}/{$name}.webp";
            if (! $this->disk()->put($path, $contents)) {
                throw new RuntimeException('Foto gagal disimpan.');
            }
            $variants[$name] = ['path' => $path, 'width' => $width, 'height' => $height, 'bytes' => strlen($contents)];
        }

        return Media::query()->create([
            'uploader_id' => $user->id, 'path' => $folder, 'variants' => $variants, 'mime' => 'image/webp',
            'bytes' => array_sum(array_column($variants, 'bytes')), 'width' => $variants['full']['width'],
            'height' => $variants['full']['height'], 'alt_text' => $alt,
        ]);
    }

    /**
     * Pemilik media adalah model dengan konstanta KIND.
     * Mengganti foto milik konten dengan daftar ini. Hanya unggahan sendiri yang belum dipakai,
     * atau yang sudah menempel di konten itu. Panggil di dalam transaksi.
     *
     * @param  list<int>  $ids
     */
    public function attach(User $user, Model $owner, array $ids, int $max): void
    {
        if (count($ids) > $max) {
            throw new DomainError('too_many_images', "Paling banyak {$max} foto.");
        }

        $media = Media::query()->whereIn('id', $ids)->where('uploader_id', $user->id)
            ->where(fn ($q) => $q->whereNull('owner_type')->orWhere(fn ($own) => $own->where('owner_type', $owner::KIND)->where('owner_id', $owner->id)))
            ->lockForUpdate()->get()->keyBy('id');
        if ($media->count() !== count(array_unique($ids)) || count(array_unique($ids)) !== count($ids)) {
            throw new DomainError('media_not_available', 'Foto tidak tersedia. Unggah ulang.');
        }

        Media::query()->where('owner_type', $owner::KIND)->where('owner_id', $owner->id)->get()
            ->each->update(['owner_type' => null, 'owner_id' => null, 'sort_order' => null]);
        foreach (array_values($ids) as $index => $id) {
            $media[$id]->refresh()->update(['owner_type' => $owner::KIND, 'owner_id' => $owner->id, 'sort_order' => $index + 1]);
        }
    }

    /** Panggil hanya setelah pemilik konten diotorisasi. */
    public function shape(Media $media): array
    {
        $expires = now()->addMinutes(RuleSetting::int('media.url_ttl_minutes'));

        return [
            'id' => $media->id,
            'alt_text' => $media->alt_text,
            'variants' => collect($media->variants)->map(fn (array $variant) => [
                'url' => $this->disk()->temporaryUrl($variant['path'], $expires),
                'width' => $variant['width'], 'height' => $variant['height'],
            ])->all(),
        ];
    }

    /** Unggahan yang tidak dipakai lebih dari sehari. Yang tercatat di laporan tetap disimpan. */
    public function prune(): int
    {
        $orphans = Media::query()->whereNull('owner_type')->where('updated_at', '<', now()->subDay())
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('content_reports')
                ->whereRaw("content_reports.target_snapshot->'media_ids' @> to_jsonb(media.id)"))
            ->get();

        foreach ($orphans as $media) {
            $this->disk()->delete(array_column($media->variants, 'path'));
            $media->delete();
        }

        return $orphans->count();
    }

    /** Foto unggahan pribadi (thread, komentar, listing, belum dipakai). Yang dilaporkan tetap disimpan sebagai bukti moderasi. */
    public function removeCommunityUploads(User $user): void
    {
        $media = Media::query()->where('uploader_id', $user->id)
            ->where(fn ($q) => $q->whereNull('owner_type')->orWhereIn('owner_type', ['thread', 'post', 'listing']))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('content_reports')
                ->whereRaw("content_reports.target_snapshot->'media_ids' @> to_jsonb(media.id)"))
            ->get();

        foreach ($media as $item) {
            $this->disk()->delete(array_column($item->variants, 'path'));
            $item->delete();
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.media_disk'));
    }

    private function decode(UploadedFile $file): \GdImage
    {
        $raw = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($raw);
        if ($info === false || ! in_array($info[2], self::TYPES, true)) {
            throw new DomainError('invalid_image', 'Hanya foto JPEG, PNG, atau WebP. Video tidak didukung.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new DomainError('invalid_image', 'Resolusi foto terlalu besar. Kecilkan dulu.');
        }

        // Gambar 24 MP butuh sekitar 100 MB saat diurai.
        ini_set('memory_limit', '384M');
        $image = @imagecreatefromstring($raw) ?: throw new DomainError('invalid_image', 'Foto rusak dan tidak bisa dibaca.');
        imagepalettetotruecolor($image);

        // Arah foto tersimpan di EXIF, yang hilang saat digambar ulang.
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $angle = match ((int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1)) {
                3 => 180, 6 => 270, 8 => 90, default => 0,
            };
            $image = $angle === 0 ? $image : imagerotate($image, $angle, 0);
        }

        return $image;
    }
}
