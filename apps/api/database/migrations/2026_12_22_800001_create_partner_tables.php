<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->string('kind', 8);
            $table->string('business_name', 120);
            $table->foreignId('regional_id')->index()->constrained('organizations')->restrictOnDelete();
            $table->string('address', 300);
            $table->string('maps_url', 300)->nullable();
            $table->string('hours', 200)->nullable();
            $table->string('services', 1000)->nullable();
            $table->string('whatsapp', 20);
            $table->string('status', 12)->default('diajukan');
            $table->timestampTz('badge_hold_at')->nullable();
            $table->string('regional_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->string('revoke_reason', 500)->nullable();
            $table->timestampTz('listings_archived_at')->nullable();
            $table->timestampsTz();
        });
        $this->check('partners', 'kind', "kind in ('bengkel', 'toko')");
        $this->check('partners', 'status', "status in ('diajukan', 'screening', 'lolos', 'ditolak', 'dicabut')");
        $this->check('partners', 'revoked', "(status = 'dicabut') = (revoked_at is not null and revoked_by is not null and revoke_reason is not null)");
        DB::statement("create unique index partners_one_per_owner_kind on partners (owner_user_id, kind) where status <> 'dicabut'");

        Schema::create('partner_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->index()->constrained()->restrictOnDelete();
            $table->string('type', 16);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('purged_at')->nullable();
            $table->timestampsTz();
        });
        $this->check('partner_documents', 'type', "type in ('ktp', 'tampak_depan', 'area_kerja', 'papan_nama', 'stok', 'bukti_toko')");

        // Satu baris per versi: harga atau manfaat baru berarti baris baru.
        Schema::create('partner_packages', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40);
            $table->string('name', 60);
            $table->unsignedSmallInteger('rank');
            $table->bigInteger('price');
            $table->unsignedSmallInteger('duration_months')->default(12);
            $table->jsonb('benefits');
            $table->string('highlight_label', 60)->nullable();
            $table->date('effective_from');
            $table->string('status', 8)->default('aktif');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['code', 'effective_from']);
        });
        $this->check('partner_packages', 'value', 'price > 0 and duration_months > 0');
        $this->check('partner_packages', 'status', "status in ('draf', 'aktif', 'arsip')");
        DB::unprepared(<<<'SQL'
            create or replace function partner_packages_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' or (to_jsonb(new) - 'status') is distinct from (to_jsonb(old) - 'status') then
                    raise exception 'versi paket tidak bisa diubah';
                end if;
                return new;
            end $$;
            create trigger partner_packages_no_tamper before update or delete on partner_packages
                for each row execute function partner_packages_guard();
            SQL);

        Schema::create('partner_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('package_id')->constrained('partner_packages')->restrictOnDelete();
            $table->string('type', 12);
            $table->bigInteger('price_snapshot');
            $table->bigInteger('amount_due');
            $table->foreignId('previous_id')->nullable()->constrained('partner_subscriptions')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->string('terms_version', 20);
            $table->string('idempotency_key', 100);
            $table->timestampsTz();

            $table->unique(['partner_id', 'idempotency_key']);
        });
        $this->check('partner_subscriptions', 'type', "type in ('baru', 'upgrade', 'perpanjangan', 'garansi')");
        $this->check('partner_subscriptions', 'amount', 'price_snapshot > 0 and amount_due >= 0');
        $this->check('partner_subscriptions', 'status', "status in ('pemeriksaan_berkas', 'antre_slot', 'menunggu_bayar', 'aktif', 'kedaluwarsa', 'diganti', 'ditolak', 'batal', 'dicabut')");
        $this->check('partner_subscriptions', 'period', "status not in ('aktif', 'kedaluwarsa', 'diganti') or (starts_at is not null and ends_at is not null and activated_at is not null)");
        DB::statement("create unique index partner_subscriptions_one_open on partner_subscriptions (partner_id) where status in ('pemeriksaan_berkas', 'antre_slot', 'menunggu_bayar')");

        // Kuota eksklusif: satu pemegang per regional per partisi, dijaga database.
        Schema::create('partner_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('regional_id')->constrained('organizations')->restrictOnDelete();
            $table->string('kind', 8);
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->string('status', 8);
            $table->timestampTz('queued_at');
            $table->timestampTz('released_at')->nullable();
            $table->timestampsTz();
        });
        $this->check('partner_slots', 'kind', "kind in ('bengkel', 'toko')");
        $this->check('partner_slots', 'status', "status in ('antre', 'ditahan', 'terisi', 'dilepas')");
        DB::statement("create unique index partner_slots_one_holder on partner_slots (regional_id, kind) where status in ('ditahan', 'terisi')");
        DB::statement("create unique index partner_slots_one_per_partner on partner_slots (partner_id) where status <> 'dilepas'");

        Schema::create('partner_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('rating');
            $table->string('body', 1000);
            $table->string('status', 16)->default('terbit');
            $table->string('reply', 1000)->nullable();
            $table->timestampTz('replied_at')->nullable();
            $table->timestampTz('hidden_at')->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('hidden_reason', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['partner_id', 'member_profile_id']);
        });
        $this->check('partner_reviews', 'rating', 'rating between 1 and 5');
        $this->check('partner_reviews', 'status', "status in ('terbit', 'disembunyikan') and (status = 'disembunyikan') = (hidden_at is not null)");

        Schema::create('partner_connected_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->foreignId('added_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['partner_id', 'member_profile_id']);
        });

        Schema::create('partner_rating_downgrades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('partner_subscriptions')->restrictOnDelete();
            $table->unsignedSmallInteger('from_rank');
            $table->jsonb('figures');
            $table->string('status', 12)->default('diusulkan');
            $table->timestampTz('appeal_deadline_at');
            $table->string('appeal_reason', 1000)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
        });
        $this->check('partner_rating_downgrades', 'status', "status in ('diusulkan', 'banding', 'berlaku', 'dibatalkan', 'diterapkan')");
        DB::statement("create unique index partner_rating_downgrades_one_open on partner_rating_downgrades (partner_id) where status in ('diusulkan', 'banding', 'berlaku')");

        $this->seedPackages();
        $this->seedRules();
    }

    public function down(): void
    {
        foreach (['partner_rating_downgrades', 'partner_connected_members', 'partner_reviews', 'partner_slots', 'partner_subscriptions', 'partner_packages', 'partner_documents', 'partners'] as $name) {
            Schema::dropIfExists($name);
        }
        DB::unprepared('drop function if exists partner_packages_guard()');
    }

    /** Nilai awal dari dokumen paket. Perubahan berikutnya berupa baris baru, bukan kode. */
    private function seedPackages(): void
    {
        $base = [
            'active_listings' => 10, 'photos_per_listing' => 5, 'pins_per_month' => 0, 'category_banners_per_month' => 0,
            'home_banner_rotation' => false, 'booth_discount_percent' => 0, 'free_main_booth' => false,
            'search_priority' => 0, 'stats_level' => null, 'highlights' => false, 'fast_response' => false,
            'guarantee' => false, 'showcases' => false, 'vouchers' => false, 'leads' => false,
            'exclusive_region' => false, 'free_coverage_per_year' => 0,
        ];
        $pro = ['active_listings' => 50, 'photos_per_listing' => 10, 'pins_per_month' => 2, 'booth_discount_percent' => 10,
            'search_priority' => 1, 'stats_level' => 'dasar', 'highlights' => true, 'fast_response' => true, 'guarantee' => true] + $base;
        $premium = ['active_listings' => null, 'photos_per_listing' => 15, 'pins_per_month' => 6, 'category_banners_per_month' => 1,
            'booth_discount_percent' => 25, 'search_priority' => 2, 'stats_level' => 'lengkap', 'showcases' => true,
            'vouchers' => true, 'free_coverage_per_year' => 1] + $pro;
        $official = ['pins_per_month' => 8, 'category_banners_per_month' => 0, 'home_banner_rotation' => true,
            'booth_discount_percent' => 0, 'free_main_booth' => true, 'search_priority' => 3, 'leads' => true,
            'exclusive_region' => true] + $premium;

        foreach ([
            ['terverifikasi', 'Terverifikasi', 1, 99_000, $base, null],
            ['pro', 'PRO', 2, 199_000, $pro, 'Paling Laris'],
            ['premium', 'Premium', 3, 349_000, $premium, 'Nilai Terbaik'],
            // Sumber utama: kuota per regional, jadi label memakai "wilayah".
            ['official', 'Official Partner', 4, 699_000, $official, 'Kuota Terbatas per Wilayah'],
        ] as [$code, $name, $rank, $price, $benefits, $label]) {
            DB::table('partner_packages')->insert([
                'code' => $code, 'name' => $name, 'rank' => $rank, 'price' => $price,
                'benefits' => json_encode($benefits), 'highlight_label' => $label, 'effective_from' => '2026-01-01',
            ]);
        }
    }

    private function seedRules(): void
    {
        foreach ([
            'terms_version' => '1', 'unit_price.pin_thread' => 25_000, 'unit_price.banner_kategori' => 75_000,
            'unit_price.banner_home' => 150_000, 'unit_price.liputan' => 150_000, 'pin_days' => 3, 'banner_days' => 7,
            'banner_lead_hours' => 48, 'renewal_window_days' => 30, 'archive_after_days' => 90, 'ktp_retention_days' => 90,
            'violations_forfeit' => 2, 'rating.min_reviews' => 20, 'rating.window_months' => 6,
            'rating.consecutive_months' => 3, 'rating.threshold_tenths' => 40, 'rating.account_age_days' => 30,
            'rating.appeal_days' => 14, 'guarantee.quiet_days' => 30, 'guarantee.claim_until_day' => 60,
            'response.window_days' => 30, 'response.min_chats' => 5, 'response.percent' => 80,
            'response.target_minutes' => 60, 'response.complaint_hours' => 48,
            // Senin (1) sampai Sabtu (6), jam WIB. Belum ada kalender libur.
            'work_days' => [1, 2, 3, 4, 5, 6], 'work_hours' => [9, 17],
        ] as $key => $value) {
            DB::table('rule_settings')->insertOrIgnore(['key' => "partners.{$key}", 'value' => json_encode($value), 'effective_from' => '2026-01-01']);
        }
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
