<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use Database\Seeders\LocalDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Setiap rute API tercatat di route-matrix.php dan menolak akun yang tidak berhak. */
class RouteMatrixTest extends TestCase
{
    use RefreshDatabase;

    /** Parameter rute ke tabel objeknya. */
    private const TABLES = [
        'account' => 'financial_accounts', 'agreement' => 'sponsorship_agreements', 'appeal' => 'appeals', 'approval' => 'expense_approvals',
        'assignment' => 'board_assignments', 'budgetLine' => 'event_budget_lines', 'candidate' => 'candidates',
        'chapterRegistration' => 'chapter_registrations', 'claim' => 'chapter_head_claims', 'committee' => 'event_committees',
        'decision' => 'decisions', 'deliverable' => 'sponsorship_deliverables', 'document' => 'org_documents',
        'downgrade' => 'partner_rating_downgrades', 'draw' => 'prize_draws', 'due' => 'org_members', 'election' => 'elections',
        'entry' => 'ledger_entries', 'event' => 'events', 'eventRefund' => 'event_refunds', 'expense' => 'expenses',
        'forumCategory' => 'forum_categories', 'income' => 'cash_incomes', 'inquiry' => 'partner_inquiries', 'invoice' => 'invoices',
        'listing' => 'listings', 'member' => 'member_profiles', 'memberRegistration' => 'member_registrations',
        'motorcycle' => 'motorcycles', 'order' => 'orders', 'orderRefund' => 'order_refunds', 'orgReport' => 'org_reports',
        'organization' => 'organizations', 'paidRequest' => 'event_paid_requests', 'partner' => 'partners',
        'partnerReview' => 'partner_reviews', 'payment' => 'payments', 'placement' => 'partner_placements', 'position' => 'positions',
        'post' => 'posts', 'prize' => 'event_prizes', 'product' => 'products', 'publicProof' => 'sponsorship_public_proofs',
        'receipt' => 'cash_receipts', 'registration' => 'event_registrations', 'report' => 'content_reports',
        'restriction' => 'posting_restrictions', 'reversal' => 'ledger_reversals', 'shipment' => 'shipments',
        'shippingRate' => 'shipping_rates', 'sponsorship' => 'sponsorships', 'term' => 'terms', 'thread' => 'threads',
        'ticketType' => 'ticket_types', 'tier' => 'sponsorship_tiers', 'unit' => 'org_units', 'variant' => 'product_variants',
        'violation' => 'content_violations', 'voucher' => 'partner_vouchers',
    ];

    /** @return array<string, array{0: string, 1: string, 2: list<string>}> */
    private function matrix(): array
    {
        return require __DIR__.'/route-matrix.php';
    }

    /** @return array<string, IlluminateRoute> */
    private function routes(): array
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/')) {
                $routes[$route->methods()[0].' '.$route->uri()] = $route;
            }
        }

        return $routes;
    }

    public function test_setiap_rute_tercatat_dengan_login_dan_batas_yang_sama(): void
    {
        $matrix = $this->matrix();
        $routes = $this->routes();

        $this->assertSame([], array_values(array_diff(array_keys($routes), array_keys($matrix))), 'Rute belum dicatat di route-matrix.php');
        $this->assertSame([], array_values(array_diff(array_keys($matrix), array_keys($routes))), 'Matriks memuat rute yang sudah tidak ada');

        foreach ($routes as $key => $route) {
            [$access, , $limits] = $matrix[$key];
            $middleware = $route->gatherMiddleware();
            $this->assertSame($access !== 'public', in_array('auth:sanctum', $middleware, true), "Login {$key}");
            $own = array_values(array_filter(array_map(
                fn ($m) => is_string($m) && str_starts_with($m, 'throttle:') ? substr($m, 9) : null, $middleware,
            ), fn (?string $name) => $name !== null && $name !== 'api'));
            $this->assertSame($limits, $own, "Batas {$key}");
            $this->assertContains('api', $middleware, "Grup api {$key}");
        }
    }

    public function test_tanpa_token_ditolak_dan_akun_tanpa_hubungan_tidak_bisa_apa_apa(): void
    {
        Storage::fake('local');
        $this->seed();
        app()->detectEnvironment(fn () => 'local');
        $this->seed(LocalDemoSeeder::class);
        app()->detectEnvironment(fn () => 'testing');
        $stranger = User::factory()->create();
        $matrix = $this->matrix();
        $bodies = require __DIR__.'/route-bodies.php';
        $problems = [];

        foreach ($matrix as $key => [$access]) {
            if ($access === 'public') {
                continue;
            }
            [$method, $path] = $this->target($key);
            $this->app['auth']->forgetGuards();
            $this->app['cache']->store('array')->flush();
            $status = $this->json($method, $path)->status();
            if ($status !== 401) {
                $problems[] = "{$key}: tanpa token mendapat {$status}";
            }
        }

        foreach ($matrix as $key => [$access]) {
            if (! in_array($access, ['guarded', 'filtered'], true)) {
                continue;
            }
            [$method, $path] = $this->target($key);
            Sanctum::actingAs($stranger);
            $this->app['cache']->store('array')->flush();
            $audited = AuditLog::query()->count();
            DB::beginTransaction();
            $response = $this->json($method, $path, $bodies[$key] ?? [], ['Idempotency-Key' => 'uji-matriks-rute-0001']);
            $status = $response->status();
            $changed = AuditLog::query()->count() !== $audited;
            DB::rollBack();

            if ($access === 'filtered') {
                if ($status !== 200 || $response->json('data') !== []) {
                    $problems[] = "{$key}: mengembalikan isi untuk akun tanpa hubungan ({$status})";
                }
            } elseif (! in_array($status, [403, 404], true) || $changed) {
                $problems[] = "{$key}: {$status}".($changed ? ' dan ada perubahan' : '').' '.($response->json('code') ?? '');
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    /** Memakai objek nyata bila data contoh punya; organisasi selalu chapter, bukan yang publik. */
    private function target(string $key): array
    {
        [$method, $uri] = explode(' ', $key);
        $path = preg_replace_callback('/\{(\w+)\??\}/', function (array $match) use ($key) {
            if ($match[1] === 'action') {
                return 'open';
            }
            if ($match[1] === 'decision' && str_contains($key, '/{decision}') && ! str_contains($key, 'decisions/')) {
                return 'approve';
            }
            if ($match[1] === 'claim' && str_contains($key, 'guarantee-claims')) {
                return (string) (DB::table('partner_guarantee_claims')->min('id') ?? 1);
            }
            $query = DB::table(self::TABLES[$match[1]]);

            // Pemilihan hanya ada di regional dan nasional.
            $level = str_ends_with($key, '{organization}/elections') ? 'regional' : 'chapter';

            return (string) (($match[1] === 'organization' ? $query->where('type', $level) : $query)->min('id') ?? 1);
        }, $uri);

        return [$method, '/'.$path];
    }
}
