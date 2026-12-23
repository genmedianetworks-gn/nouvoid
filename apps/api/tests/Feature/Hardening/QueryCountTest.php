<?php

namespace Tests\Feature\Hardening;

use App\Modules\Community\Models\Listing;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\BoardAssignment;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finance\CashTestCase;

/** Jumlah query daftar dijaga, dan ingatan izin tidak boleh melewati perubahan data. */
class QueryCountTest extends CashTestCase
{
    public function test_daftar_listing_tidak_menambah_query_per_baris(): void
    {
        $member = $this->member($this->chapterA)->user;
        $seller = $this->member($this->chapterA);
        $make = fn (int $n) => Listing::query()->create([
            'seller_member_id' => $seller->id, 'seller_user_id' => $seller->user_id, 'organization_id' => $this->chapterA->id,
            'category' => Listing::CATEGORIES[0], 'title' => "Barang {$n}", 'description' => 'uji', 'price' => 1000,
            'condition' => Listing::CONDITIONS[0], 'location' => 'uji', 'status' => 'aktif', 'expires_at' => now()->addDays(10), 'idempotency_key' => "q{$n}",
        ]);
        $count = function () use ($member): int {
            $this->actAs($member);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/listings')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $make(1);
        $make(2);
        $few = $count();
        foreach (range(3, 12) as $n) {
            $make($n);
        }

        $this->assertLessThanOrEqual($few + 1, $count());
    }

    public function test_ingatan_izin_dibuang_begitu_ada_perubahan(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $permissions = app(EffectivePermissions::class);
        $this->assertTrue($permissions->holdsAnywhere($head, Permission::VerifyPayments) || $permissions->grants($head)->isNotEmpty());

        DB::enableQueryLog();
        $permissions->grants($head);
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();

        BoardAssignment::query()->whereHas('memberProfile', fn ($q) => $q->where('user_id', $head->id))->update(['status' => 'selesai', 'ends_on' => '2026-01-02']);

        $this->assertCount(0, $permissions->grants($head));
    }
}
