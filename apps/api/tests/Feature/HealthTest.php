<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_is_ok_with_real_postgresql_and_redis(): void
    {
        config(['ops.require_scheduler' => false]);
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson([
                'status' => 'ok',
                'checks' => ['database' => 'ok', 'redis' => 'ok', 'queue' => 'ok', 'storage' => 'ok', 'scheduler' => 'fail'],
            ]);
    }

    public function test_health_returns_503_without_leaking_details(): void
    {
        DB::shouldReceive('select')->andThrow(new RuntimeException('host=10.1.2.3 password=rahasia'));
        Redis::shouldReceive('connection')->andThrow(new RuntimeException('redis down'));

        $response = $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertExactJson([
                'status' => 'fail',
                'checks' => ['database' => 'fail', 'redis' => 'fail', 'queue' => 'fail', 'storage' => 'ok', 'scheduler' => 'fail'],
            ]);

        $this->assertStringNotContainsString('rahasia', $response->getContent());
    }

    public function test_cors_only_allows_configured_origins(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:3000', 'http://127.0.0.1:3000']]);

        $this->options('/api/v1/health', [], [
            'Origin' => 'http://localhost:3000',
            'Access-Control-Request-Method' => 'GET',
        ])->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');

        $this->options('/api/v1/health', [], [
            'Origin' => 'https://situs-lain.example',
            'Access-Control-Request-Method' => 'GET',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
