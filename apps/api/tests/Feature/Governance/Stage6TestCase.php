<?php

namespace Tests\Feature\Governance;

use App\Models\User;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

abstract class Stage6TestCase extends GovernanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function api(?User $user, string $method, string $path, array $data = []): TestResponse
    {
        if ($user === null) {
            $this->app['auth']->forgetGuards();
        } else {
            Sanctum::actingAs($user);
        }

        return $this->call($method, "/api/v1{$path}", $data, [], array_filter($data, fn ($v) => $v instanceof UploadedFile), ['HTTP_ACCEPT' => 'application/json']);
    }

    protected function supervisor(): User
    {
        $unit = OrgUnit::query()->firstOrCreate(
            ['organization_id' => $this->national->id, 'function' => 'pengawas'], ['name' => 'Dewan pengawas'],
        );

        return $this->officer($this->national, 'dewan_pengawas', $unit);
    }

    /** Anggota chapter biasa sebagai akun. */
    protected function memberUser(?Organization $home = null): User
    {
        return $this->member($home)->user;
    }

    protected function pdf(string $name = 'berkas.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 20, 'application/pdf');
    }

    protected function claimData(array $overrides = []): array
    {
        return $overrides + [
            'mandate_basis' => 'Hasil musyawarah chapter', 'term_name' => '2026-2028',
            'term_starts_on' => '2026-12-01', 'term_ends_on' => '2028-11-30',
        ];
    }
}
