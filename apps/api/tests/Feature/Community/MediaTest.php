<?php

namespace Tests\Feature\Community;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MediaTest extends CommunityTestCase
{
    public function test_images_are_redrawn_without_exif_in_three_sizes(): void
    {
        $file = $this->photo();
        $this->assertStringContainsString('GPS-RAHASIA', file_get_contents($file->getRealPath()));

        $response = $this->upload($this->writer(), $file)->assertCreated();

        $variants = json_decode(DB::table('media')->value('variants'), true);
        $this->assertEqualsCanonicalizing([320, 800, 1600], array_column($variants, 'width'));
        foreach ($variants as $variant) {
            $stored = Storage::disk('local')->get($variant['path']);
            $this->assertStringNotContainsString('GPS-RAHASIA', $stored);
            $this->assertStringNotContainsString('Exif', $stored);
            $this->assertSame('image/webp', getimagesizefromstring($stored)['mime']);
        }
        $this->assertStringContainsString('signature=', $response->json('data.variants.thumb.url'));
    }

    public function test_video_and_other_files_are_rejected(): void
    {
        $user = $this->writer();
        $video = UploadedFile::fake()->createWithContent('video.mp4', "\0\0\0\x18ftypmp42".str_repeat('a', 100));
        $gif = UploadedFile::fake()->createWithContent('a.gif', base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw=='));
        $disguised = UploadedFile::fake()->createWithContent('foto.jpg', 'bukan gambar');

        foreach ([$video, $gif, $disguised] as $file) {
            $this->upload($user, $file)->assertUnprocessable()->assertJsonPath('code', 'invalid_image');
        }
        $this->assertSame(0, DB::table('media')->count());
    }

    public function test_thread_takes_at_most_five_photos(): void
    {
        $category = $this->category();
        $author = $this->writer();
        $ids = $this->mediaIds($author, 6);
        $path = "/forum/categories/{$category->id}/threads";

        $this->post_($author, $path, ['title' => 'Galeri', 'body' => 'x', 'media_ids' => $ids])->assertUnprocessable()->assertJsonPath('code', 'too_many_images');
        $thread = $this->post_($author, $path, ['title' => 'Galeri', 'body' => 'x', 'media_ids' => array_slice($ids, 0, 5)])->assertCreated()->json('data.id');
        $this->assertCount(5, $this->get_($author, "/forum/threads/{$thread}")->json('data.media'));
        $this->assertRejectedByDatabase('media_thread_photos_check', fn () => DB::table('media')->where('id', $ids[5])
            ->update(['owner_type' => 'thread', 'owner_id' => $thread, 'sort_order' => 6]));
    }

    public function test_someone_elses_media_cannot_be_used(): void
    {
        $ids = $this->mediaIds($this->writer(), 1);

        $this->post_($this->writer(), '/listings', $this->listingData(['media_ids' => $ids]))->assertUnprocessable()->assertJsonPath('code', 'media_not_available');
        $this->assertSame(0, DB::table('listings')->count());
    }

    public function test_unattached_media_is_pruned_after_a_day(): void
    {
        $user = $this->writer();
        [$orphan, $used] = $this->mediaIds($user, 2);
        $this->listing($user, ['media_ids' => [$used]]);

        $this->travel(25)->hours();
        $this->artisan('media:prune')->assertSuccessful();

        $this->assertDatabaseMissing('media', ['id' => $orphan]);
        $this->assertDatabaseHas('media', ['id' => $used]);
    }
}
