<?php

namespace Tests\Feature\Governance;

use App\Modules\Organization\Documents\OrgDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DocumentTest extends Stage6TestCase
{
    private function upload($user, int $organization, array $data = [])
    {
        return $this->api($user, 'POST', "/organizations/{$organization}/documents", $data + [
            'type' => 'ad_art', 'title' => 'AD/ART', 'version' => '2', 'issued_on' => '2026-12-01',
            'visibility' => 'publik', 'file' => $this->pdf(),
        ]);
    }

    private function publish($user, array $data = []): int
    {
        $id = $this->upload($user, $this->national->id, $data)->assertCreated()->json('data.id');
        $this->api($user, 'POST', "/documents/{$id}/publish")->assertOk();

        return $id;
    }

    public function test_only_one_adart_version_is_current_and_the_old_one_is_kept(): void
    {
        $centre = $this->officer($this->national, 'ketua_pusat');
        $first = $this->publish($centre);
        $second = $this->publish($centre, ['version' => '3']);

        $this->assertSame('digantikan', OrgDocument::query()->findOrFail($first)->status);
        $this->assertSame($first, OrgDocument::query()->findOrFail($second)->replaces_id);
        Storage::disk('local')->assertExists(OrgDocument::query()->findOrFail($first)->path);
        $this->assertRejectedByDatabase('org_documents_one_current', fn () => DB::table('org_documents')->insert(
            ['id' => 900] + collect(DB::table('org_documents')->find($second))->except('id')->put('version', '9')->all()));
        $this->assertRejectedByDatabase('tidak bisa diubah', fn () => DB::table('org_documents')->where('id', $first)->update(['title' => 'x']));
        $this->api($centre, 'PATCH', "/documents/{$second}", ['title' => 'x'])->assertStatus(409)->assertJsonPath('code', 'document_locked');

        // Versi yang disetujui pendaftar mengikuti dokumen yang berlaku.
        $this->api(null, 'GET', '/membership/registration-options')->assertOk()->assertJsonPath('data.adart_version', '3');
    }

    public function test_several_decrees_can_be_current_at_once(): void
    {
        $centre = $this->officer($this->national, 'ketua_pusat');
        $this->publish($centre, ['type' => 'sk', 'title' => 'SK 1', 'version' => '1']);
        $this->publish($centre, ['type' => 'sk', 'title' => 'SK 2', 'version' => '1']);

        $this->assertSame(2, OrgDocument::query()->where('status', 'berlaku')->count());
    }

    public function test_visibility_decides_who_can_download(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $member = $this->memberUser();
        $outsider = $this->memberUser($this->chapterB);
        $ids = [];
        foreach (['publik', 'anggota', 'pengurus'] as $visibility) {
            $ids[$visibility] = $this->upload($head, $this->chapterA->id, ['type' => 'lainnya', 'visibility' => $visibility])
                ->assertCreated()->json('data.id');
        }
        $this->api($member, 'GET', "/documents/{$ids['publik']}/url")->assertNotFound(); // masih draf
        foreach ($ids as $id) {
            $this->api($head, 'POST', "/documents/{$id}/publish")->assertOk();
        }

        $can = fn ($user, string $v) => $this->api($user, 'GET', "/documents/{$ids[$v]}/url")->status();
        $this->assertSame([200, 404, 404], [$can(null, 'publik'), $can(null, 'anggota'), $can(null, 'pengurus')]);
        $this->assertSame([200, 200, 404], [$can($member, 'publik'), $can($member, 'anggota'), $can($member, 'pengurus')]);
        $this->assertSame([200, 404, 404], [$can($outsider, 'publik'), $can($outsider, 'anggota'), $can($outsider, 'pengurus')]);
        $this->assertSame(200, $can($head, 'pengurus'));
        $this->assertSame(200, $can($this->officer($this->west, 'ketua_regional'), 'pengurus'));
        $this->assertSame(404, $can($this->officer($this->east, 'ketua_regional'), 'pengurus'));
        $this->assertSame(404, $can($this->supervisor(), 'pengurus'));
        $this->api($outsider, 'GET', "/organizations/{$this->chapterA->id}/documents")->assertOk()->assertJsonCount(1, 'data');
        $this->api(null, 'GET', '/public/documents')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_only_the_head_of_that_organization_manages_documents(): void
    {
        $head = $this->officer($this->chapterB, 'ketua_chapter');
        $this->upload($head, $this->chapterA->id, ['type' => 'lainnya'])->assertForbidden();
        $this->upload($this->memberUser(), $this->chapterA->id)->assertForbidden();
        $this->upload($head, $this->chapterB->id, ['type' => 'lainnya', 'file' => UploadedFile::fake()->create('x.zip', 5, 'application/zip')])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_document');
    }
}
