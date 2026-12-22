<?php

namespace Tests\Feature\Community;

use App\Models\User;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Governance\GovernanceTestCase;

abstract class CommunityTestCase extends GovernanceTestCase
{
    private int $key = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.local.root' => storage_path('framework/testing/media')]);
        Storage::forgetDisk('local');
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory('media');
        parent::tearDown();
    }

    /** Akun anggota yang sudah menyetujui aturan komunitas. */
    protected function writer(?Organization $home = null): User
    {
        return $this->accept($this->member($home)->user);
    }

    protected function moderator(Organization $organization, string $role = 'moderator_chapter'): User
    {
        return $this->accept($this->officer($organization, $role));
    }

    protected function accept(User $user): User
    {
        DB::table('community_rule_acceptances')->insertOrIgnore(['user_id' => $user->id, 'version' => '1', 'accepted_at' => now()]);

        return $user;
    }

    protected function category(?Organization $organization = null, string $visibility = 'anggota', ?string $name = null): ForumCategory
    {
        $organization ??= $this->national;

        return ForumCategory::query()->create([
            'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
            'name' => $name ?? 'Kategori '.++$this->key, 'visibility' => $visibility,
        ]);
    }

    protected function call_(?User $user, string $method, string $path, array $data = [], ?string $key = null): TestResponse
    {
        if ($user === null) {
            $this->app['auth']->forgetGuards();
        } else {
            Sanctum::actingAs($user);
        }
        $this->key++;

        return $this->json($method, "/api/v1{$path}", $data, ['Idempotency-Key' => $key ?? "kunci-{$this->key}"]);
    }

    protected function get_(?User $user, string $path): TestResponse
    {
        return $this->call_($user, 'GET', $path);
    }

    protected function post_(User $user, string $path, array $data = [], ?string $key = null): TestResponse
    {
        return $this->call_($user, 'POST', $path, $data, $key);
    }

    protected function thread(User $author, ForumCategory $category, array $data = []): int
    {
        return $this->post_($author, "/forum/categories/{$category->id}/threads", $data + [
            'title' => 'Topik '.++$this->key, 'body' => 'Isi topik contoh.',
        ])->assertCreated()->json('data.id');
    }

    protected function reply(User $author, int $thread, ?int $parent = null, string $body = 'Balasan contoh.'): TestResponse
    {
        return $this->post_($author, "/forum/threads/{$thread}/posts", ['body' => $body, 'parent_id' => $parent]);
    }

    protected function listingData(array $extra = []): array
    {
        return $extra + [
            'category' => 'sparepart', 'title' => 'Barang '.++$this->key, 'description' => 'Kondisi baik.',
            'price' => 150_000, 'condition' => 'bekas', 'location' => 'Kota Contoh',
        ];
    }

    protected function listing(User $seller, array $extra = []): int
    {
        return $this->post_($seller, '/listings', $this->listingData($extra))->assertCreated()->json('data.id');
    }

    /** JPEG asli yang diberi segmen EXIF berisi penanda lokasi. */
    protected function photo(int $width = 2000, int $height = 1000, int $shade = 1): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, $shade % 256, 120, 90));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        $payload = "Exif\0\0".'GPS-RAHASIA-LOKASI';
        $segment = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        return UploadedFile::fake()->createWithContent('foto.jpg', substr($jpeg, 0, 2).$segment.substr($jpeg, 2));
    }

    protected function upload(User $user, ?UploadedFile $file = null): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->post('/api/v1/media', ['image' => $file ?? $this->photo(40, 40)], ['Accept' => 'application/json']);
    }

    protected function mediaIds(User $user, int $count): array
    {
        return array_map(fn () => $this->upload($user)->assertCreated()->json('data.id'), range(1, $count));
    }
}
