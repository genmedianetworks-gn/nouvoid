<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['partner_leads', 'partner_guarantee_claims', 'partner_benefit_usage', 'partner_response_metrics',
        'partner_inquiry_messages', 'partner_inquiries', 'partner_showcase_listings', 'partner_showcases', 'partner_highlights',
        'partner_events', 'partner_voucher_claims', 'partner_vouchers', 'partner_placements'];

    public function up(): void
    {
        // Jatah bulanan dihitung dari baris ini; tidak ada penghitung terpisah yang bisa meleset.
        Schema::create('partner_placements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->index()->constrained()->restrictOnDelete();
            $table->string('type', 16);
            $table->foreignId('thread_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('forum_category_id')->nullable()->constrained('forum_categories')->restrictOnDelete();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->string('status', 12);
            $table->string('source', 8);
            $table->foreignId('invoice_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestampsTz();
        });
        $this->check('partner_placements', 'type', "type in ('pin_thread', 'banner_kategori', 'banner_home')");
        $this->check('partner_placements', 'status', "status in ('diajukan', 'disetujui', 'ditolak', 'dibatalkan')");
        $this->check('partner_placements', 'source', "source in ('jatah', 'satuan')");
        $this->check('partner_placements', 'target', "(type = 'pin_thread') = (thread_id is not null) and (type = 'banner_home') = (forum_category_id is null)");
        $this->check('partner_placements', 'period', 'ends_at > starts_at');

        Schema::create('partner_vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->index()->constrained()->restrictOnDelete();
            $table->string('title', 120);
            $table->string('terms', 1000);
            $table->date('valid_from');
            $table->date('valid_until');
            $table->unsignedInteger('quota');
            $table->unsignedInteger('claimed')->default(0);
            $table->string('status', 12)->default('diajukan');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestampsTz();
        });
        $this->check('partner_vouchers', 'value', "quota > 0 and claimed <= quota and valid_until >= valid_from and btrim(terms) <> ''");
        $this->check('partner_vouchers', 'status', "status in ('diajukan', 'disetujui', 'ditolak', 'dihentikan')");

        Schema::create('partner_voucher_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voucher_id')->constrained('partner_vouchers')->restrictOnDelete();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->string('code', 16)->unique();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['voucher_id', 'member_profile_id']);
        });

        // Statistik hanya berasal dari log ini.
        Schema::create('partner_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->string('type', 16);
            $table->foreignId('listing_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('member_profile_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source', 20)->default('langsung');
            $table->date('occurred_on');
            $table->boolean('valid')->default(false);
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['partner_id', 'type', 'occurred_on']);
        });
        $this->check('partner_events', 'type', "type in ('lihat_profil', 'lihat_listing', 'klik_wa')");
        $this->check('partner_events', 'valid', "not valid or (type = 'klik_wa' and member_profile_id is not null)");
        DB::statement('create unique index partner_events_one_valid_click on partner_events (partner_id, member_profile_id, occurred_on) where valid');
        DB::unprepared(<<<'SQL'
            create or replace function partner_events_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'log kejadian mitra hanya bertambah';
            end $$;
            create trigger partner_events_no_change before update or delete on partner_events
                for each row execute function partner_events_append_only();
            create view partner_stats as
                select partner_id, occurred_on, source,
                    count(*) filter (where type = 'lihat_profil') as profile_views,
                    count(*) filter (where type = 'lihat_listing') as listing_views,
                    count(*) filter (where type = 'klik_wa' and valid) as whatsapp_clicks
                from partner_events group by partner_id, occurred_on, source;
            SQL);

        Schema::create('partner_highlights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->string('title', 12);
            $table->unsignedSmallInteger('sort_order');
            $table->timestampsTz();

            $table->unique(['partner_id', 'title']);
        });
        $this->check('partner_highlights', 'title', "title in ('katalog', 'testimoni', 'promo')");

        Schema::create('partner_showcases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->timestampsTz();

            $table->unique(['partner_id', 'name']);
        });
        Schema::create('partner_showcase_listings', function (Blueprint $table) {
            $table->foreignId('showcase_id')->constrained('partner_showcases')->cascadeOnDelete();
            $table->foreignId('listing_id')->constrained()->restrictOnDelete();
            $table->primary(['showcase_id', 'listing_id']);
        });

        Schema::create('partner_inquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 8);
            $table->timestampTz('first_reply_at')->nullable();
            $table->timestampsTz();
        });
        $this->check('partner_inquiries', 'type', "type in ('chat', 'komplain')");
        Schema::create('partner_inquiry_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inquiry_id')->index()->constrained('partner_inquiries')->restrictOnDelete();
            $table->foreignId('sender_user_id')->constrained('users')->restrictOnDelete();
            $table->string('body', 1000);
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('partner_response_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->date('period');
            $table->unsignedInteger('chats');
            $table->unsignedInteger('avg_reply_minutes')->nullable();
            $table->unsignedSmallInteger('percent_on_target')->nullable();
            $table->unsignedInteger('complaints');
            $table->unsignedInteger('complaints_on_time');
            $table->boolean('fast_response');
            $table->timestampTz('computed_at');

            $table->unique(['partner_id', 'period']);
        });

        Schema::create('partner_benefit_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('partner_subscriptions')->restrictOnDelete();
            $table->string('type', 16);
            $table->foreignId('placement_id')->nullable()->unique()->constrained('partner_placements')->restrictOnDelete();
            $table->string('reference', 200)->nullable();
            $table->date('used_on');
            $table->bigInteger('value')->default(0);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });
        $this->check('partner_benefit_usage', 'type', "type in ('pin_thread', 'banner_kategori', 'banner_home', 'liputan', 'diskon_booth', 'booth_utama') and value >= 0");

        Schema::create('partner_guarantee_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('partner_subscriptions')->restrictOnDelete();
            $table->unsignedInteger('valid_clicks');
            $table->bigInteger('used_value');
            $table->bigInteger('refund_amount');
            $table->jsonb('formula');
            $table->string('status', 12)->default('diajukan');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('bank_reference', 64)->nullable();
            $table->date('transferred_on')->nullable();
            $table->timestampsTz();
        });
        $this->check('partner_guarantee_claims', 'value', 'refund_amount >= 0 and used_value >= 0');
        $this->check('partner_guarantee_claims', 'status', "status in ('diajukan', 'disetujui', 'ditolak', 'dikembalikan')");
        DB::statement("create unique index partner_guarantee_claims_one on partner_guarantee_claims (partner_id) where status <> 'ditolak'");

        Schema::create('partner_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->string('type', 10);
            $table->boolean('forwarded')->default(true);
            $table->timestampTz('created_at')->useCurrent();
        });
        $this->check('partner_leads', 'type', "type in ('penawaran', 'servis')");
    }

    public function down(): void
    {
        DB::unprepared('drop view if exists partner_stats');
        foreach (self::TABLES as $name) {
            Schema::dropIfExists($name);
        }
        DB::unprepared('drop function if exists partner_events_append_only()');
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
