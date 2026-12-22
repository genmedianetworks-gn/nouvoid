<?php

namespace Tests\Feature\Organization;

use App\Modules\Organization\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HierarchyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_chapter_cannot_sit_directly_under_the_national_organization(): void
    {
        $national = Organization::factory()->nasional()->create();

        $this->assertRejectedByDatabase('organizations_parent_foreign', function () use ($national) {
            Organization::factory()->create(['type' => 'chapter', 'parent_id' => $national->id]);
        });
    }

    public function test_a_regional_cannot_sit_under_a_chapter(): void
    {
        $chapter = Organization::factory()->chapter()->create();

        $this->assertRejectedByDatabase('organizations_parent_foreign', function () use ($chapter) {
            Organization::factory()->create(['type' => 'regional', 'parent_id' => $chapter->id]);
        });
    }

    public function test_only_the_national_organization_has_no_parent_and_there_is_only_one(): void
    {
        $national = Organization::factory()->nasional()->create();

        $this->assertRejectedByDatabase('organizations_root_check', function () {
            Organization::factory()->create(['type' => 'regional', 'parent_id' => null]);
        });
        $this->assertRejectedByDatabase('organizations_root_check', function () use ($national) {
            Organization::factory()->create(['type' => 'nasional', 'parent_id' => $national->id]);
        });
        $this->assertRejectedByDatabase('organizations_one_national', function () {
            Organization::factory()->nasional()->create(['name' => 'Nasional Kedua']);
        });
    }

    public function test_a_parent_with_children_cannot_change_type(): void
    {
        $chapter = Organization::factory()->chapter()->create();

        $this->assertRejectedByDatabase('organizations_parent_foreign', function () use ($chapter) {
            $chapter->parent->update(['type' => 'chapter']);
        });
    }

    public function test_status_values_and_reason_are_enforced(): void
    {
        $chapter = Organization::factory()->chapter()->create();

        $this->assertRejectedByDatabase('organizations_status_check', function () use ($chapter) {
            \DB::table('organizations')->where('id', $chapter->id)->update(['status' => 'bubar']);
        });
        $this->assertRejectedByDatabase('organizations_status_reason_check', function () use ($chapter) {
            $chapter->update(['status' => 'ditangguhkan', 'status_reason' => null]);
        });
    }
}
