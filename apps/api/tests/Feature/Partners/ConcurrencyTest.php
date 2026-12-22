<?php

namespace Tests\Feature\Partners;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerSlot;
use App\Modules\Partners\Models\Voucher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/** Proses kedua harus bisa membaca datanya, jadi data di-commit lalu database dibersihkan. */
class ConcurrencyTest extends PartnerTestCase
{
    public function beginDatabaseTransaction(): void {}

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        $this->artisan('migrate:fresh');
        parent::tearDown();
    }

    /**
     * Menahan satu baris, menjalankan semua proses sampai menunggu kunci, lalu melepasnya.
     *
     * @return list<string>
     */
    private function race(Model $held, array $commands): array
    {
        config(['database.connections.holder' => config('database.connections.pgsql')]);
        $holder = DB::connection('holder');
        $holder->beginTransaction();
        $holder->select("select id from {$held->getTable()} where id = ? for update", [$held->getKey()]);

        $now = Carbon::now('Asia/Jakarta')->format('Y-m-d H:i:s');
        $processes = array_map(function (array $arguments) use ($now) {
            $process = new Process([PHP_BINARY, __DIR__.'/race.php', ...array_map(strval(...), [...$arguments, $now])], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => config('database.connections.pgsql.database'),
            ], null, 60);
            $process->start();

            return $process;
        }, $commands);

        $deadline = microtime(true) + 30;
        do {
            usleep(100_000);
            $waiting = DB::scalar("select count(*) from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock'");
        } while ($waiting < count($commands) && microtime(true) < $deadline);
        $holder->commit();

        $output = array_map(function (Process $process) {
            $process->wait();

            return trim($process->getOutput().$process->getErrorOutput());
        }, $processes);
        $this->assertSame(count($commands), (int) $waiting, 'Proses tidak sempat berebut: '.implode(' | ', $output));
        sort($output);

        return $output;
    }

    public function test_last_official_slot_is_never_filled_twice(): void
    {
        $partners = array_map(function () {
            $partner = $this->apply($this->account_());
            $this->subscribe($partner, 'official')->assertCreated();

            return $partner;
        }, [1, 2]);

        $results = $this->race(Organization::query()->findOrFail($this->west->id),
            array_map(fn (Partner $p) => ['approve', $this->staff()->id, $p->id], $partners));

        $this->assertSame(['ok', 'ok'], $results);
        $this->assertSame(['antre', 'ditahan'], PartnerSlot::query()->orderBy('status')->pluck('status')->all());
        $this->assertSame(1, DB::table('invoices')->count());
    }

    public function test_listing_limit_holds_under_a_race(): void
    {
        $partner = $this->active('terverifikasi', 'toko');
        foreach (range(1, 9) as $i) {
            $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/listings", $this->listingData())->assertCreated();
        }

        $command = ['listing', $partner->owner_user_id, $partner->id];
        $this->assertSame(['listing_limit_reached', 'ok'], $this->race($partner, [$command, $command]));
    }

    public function test_last_pin_quota_is_used_once(): void
    {
        $owner = $this->memberUser();
        $partner = $this->active('pro', owner: $owner);
        $category = $this->category();
        $this->api($owner, 'POST', "/me/partners/{$partner->id}/pins", ['thread_id' => $this->thread($owner, $category)])->assertCreated();

        $results = $this->race($partner, [
            ['pin', $owner->id, $this->thread($owner, $category)], ['pin', $owner->id, $this->thread($owner, $category)],
        ]);

        $this->assertSame(['ok', 'quota_exhausted'], $results);
    }

    public function test_last_voucher_is_claimed_once(): void
    {
        $partner = $this->active('premium');
        $voucher = $this->api($partner->owner, 'POST', "/me/partners/{$partner->id}/vouchers", [
            'title' => 'x', 'terms' => 'x', 'valid_from' => '2026-12-22', 'valid_until' => '2027-01-31', 'quota' => 1,
        ])->assertCreated()->json('data.id');
        $this->api($this->staff(), 'POST', "/partner-vouchers/{$voucher}/approve")->assertOk();

        $results = $this->race(Voucher::query()->findOrFail($voucher), [
            ['voucher', $this->memberUser()->id, $voucher], ['voucher', $this->memberUser()->id, $voucher],
        ]);

        $this->assertSame(['ok', 'voucher_sold_out'], $results);
    }

    public function test_two_clicks_at_once_count_once(): void
    {
        $partner = $this->active('pro');
        $command = ['click', $this->memberUser()->id, $partner->id];

        $this->assertSame(['ok', 'ok'], $this->race($partner, [$command, $command]));
        $this->assertSame(1, DB::table('partner_events')->where('valid', true)->count());
    }

    public function test_guarantee_claim_and_upgrade_cannot_both_pass(): void
    {
        $partner = $this->active('pro');
        $this->travel_('2027-01-25 10:00');

        $results = $this->race($partner, [['guarantee', $partner->owner_user_id, $partner->id], ['upgrade', $partner->owner_user_id, $partner->id]]);

        $this->assertContains('ok', $results);
        $this->assertTrue(in_array('subscription_open', $results, true) || in_array('guarantee_not_eligible', $results, true), implode(',', $results));
    }

    public function test_revocation_racing_a_verification_never_leaves_an_active_subscription(): void
    {
        $partner = $this->apply($this->account_());
        $this->subscribe($partner, 'pro');
        $this->approve($partner);
        $invoice = $this->invoiceIdOf($partner);
        $payment = $this->payInvoice($partner, $invoice);

        $results = $this->race(Invoice::query()->findOrFail($invoice), [
            ['revoke', $this->staff()->id, $partner->id], ['verify', $this->treasurer()->id, $payment],
        ]);

        $this->assertContains('ok', $results);
        $this->assertSame('dicabut', $partner->refresh()->status);
        $this->assertSame(0, $partner->subscriptions()->where('status', 'aktif')->count());
    }
}
