<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use Database\Seeders\StagingDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class StagingSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_does_nothing_outside_staging(): void
    {
        foreach (['production', 'local', 'testing'] as $environment) {
            $this->app['env'] = $environment;
            (new StagingDemoSeeder)->setContainer($this->app)->run();
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_staging_accounts_use_tester_addresses_and_unknown_passwords(): void
    {
        Storage::fake('local');
        $this->app['env'] = 'staging';
        config(['ops.staging_tester_email' => 'uji@example.org']);

        $this->seed(StagingDemoSeeder::class);

        $this->assertNotNull(User::findByEmail('uji+anggota@example.org'));
        $this->assertSame(0, User::query()->where('email', 'like', '%@example.test')->count());
        $this->assertFalse(Hash::check(StagingDemoSeeder::PASSWORD, User::findByEmail('uji+admin@example.org')->password));
        $this->expectException(RuntimeException::class);
        $this->seed(StagingDemoSeeder::class);
    }
}
