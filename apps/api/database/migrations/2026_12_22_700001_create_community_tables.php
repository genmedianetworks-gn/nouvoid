<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('organization_type', 16);
            $table->string('name', 80);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('visibility', 8)->default('anggota');
            $table->string('status', 8)->default('aktif');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->foreign(['organization_id', 'organization_type'])
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
        });
        $this->check('forum_categories', 'organization', "organization_type in ('nasional', 'chapter')");
        $this->check('forum_categories', 'visibility', "visibility in ('publik', 'anggota', 'chapter')");
        // Publik hanya untuk kategori nasional; 'chapter' hanya untuk kategori chapter.
        $this->check('forum_categories', 'public_national', "visibility <> 'publik' or organization_type = 'nasional'");
        $this->check('forum_categories', 'chapter_only', "visibility <> 'chapter' or organization_type = 'chapter'");
        $this->check('forum_categories', 'status', "status in ('aktif', 'arsip')");
        DB::statement('create unique index forum_categories_name_unique on forum_categories (organization_id, lower(name))');

        Schema::create('threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('forum_categories')->restrictOnDelete();
            $table->foreignId('author_member_id')->constrained('member_profiles')->restrictOnDelete();
            $table->string('title', 150);
            $table->text('body');
            $table->string('status', 16)->default('terbit');
            $table->timestampTz('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('hidden_at')->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('hidden_reason', 500)->nullable();
            $table->timestampTz('last_activity_at');
            $table->string('idempotency_key', 100);
            $table->timestampsTz();

            $table->unique(['author_member_id', 'idempotency_key']);
            $table->index(['category_id', 'last_activity_at']);
        });
        $this->check('threads', 'status', "status in ('terbit', 'dikunci', 'disembunyikan')");
        $this->check('threads', 'locked', "status <> 'dikunci' or locked_at is not null");
        $this->check('threads', 'hidden', "(status = 'disembunyikan') = (hidden_at is not null)");

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable()->index();
            $table->unsignedSmallInteger('depth')->default(1);
            $table->foreignId('author_member_id')->constrained('member_profiles')->restrictOnDelete();
            $table->text('body');
            $table->string('status', 16)->default('terbit');
            $table->timestampTz('hidden_at')->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('hidden_reason', 500)->nullable();
            $table->string('idempotency_key', 100);
            $table->timestampsTz();

            $table->unique(['author_member_id', 'idempotency_key']);
            $table->unique(['id', 'thread_id']);
            $table->index(['thread_id', 'parent_id']);
        });
        // Induk balasan selalu di thread yang sama.
        DB::statement('alter table posts add constraint posts_parent_foreign foreign key (parent_id, thread_id) references posts (id, thread_id)');
        $this->check('posts', 'status', "status in ('terbit', 'disembunyikan')");
        $this->check('posts', 'hidden', "(status = 'disembunyikan') = (hidden_at is not null)");
        $this->check('posts', 'depth', '(parent_id is null) = (depth = 1)');

        Schema::create('reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_profile_id')->constrained()->restrictOnDelete();
            $table->foreignId('thread_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('post_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 16);
            $table->timestampsTz();

            // Satu reaksi per anggota per target; NULL tidak dianggap sama.
            $table->unique(['thread_id', 'member_profile_id']);
            $table->unique(['post_id', 'member_profile_id']);
        });
        $this->check('reactions', 'target', '(thread_id is null) <> (post_id is null)');
        $this->check('reactions', 'type', "type in ('suka', 'terima_kasih', 'setuju')");

        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_member_id')->constrained('member_profiles')->restrictOnDelete();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('category', 16);
            $table->string('title', 120);
            $table->text('description');
            $table->bigInteger('price');
            $table->string('condition', 8);
            $table->string('location', 100);
            $table->string('whatsapp', 20)->nullable();
            $table->string('status', 8)->default('aktif');
            $table->string('closed_reason', 16)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('sold_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('hidden_at')->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('hidden_reason', 500)->nullable();
            $table->string('idempotency_key', 100);
            $table->timestampsTz();

            $table->unique(['seller_member_id', 'idempotency_key']);
            $table->index(['status', 'category', 'created_at']);
        });
        $this->check('listings', 'category', "category in ('motor', 'sparepart', 'aksesori')");
        $this->check('listings', 'condition', "condition in ('baru', 'bekas')");
        $this->check('listings', 'price', 'price > 0');
        $this->check('listings', 'status', "status in ('aktif', 'terjual', 'ditutup')");
        $this->check('listings', 'sold', "(status = 'terjual') = (sold_at is not null)");
        $this->check('listings', 'closed', "(status = 'ditutup') = (closed_reason is not null)");
        $this->check('listings', 'closed_reason', "closed_reason in ('pemilik', 'kedaluwarsa')");
        DB::statement("create unique index listings_one_active_title on listings (seller_member_id, category, lower(title)) where status = 'aktif'");

        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type', 16)->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->foreignId('uploader_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('sort_order')->nullable();
            $table->string('path', 200);
            $table->jsonb('variants');
            $table->string('type', 8)->default('gambar');
            $table->string('mime', 30);
            $table->unsignedBigInteger('bytes');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->string('alt_text', 200)->nullable();
            $table->string('processing_status', 8)->default('siap');
            $table->boolean('is_private')->default(true);
            $table->timestampsTz();

            $table->unique(['owner_type', 'owner_id', 'sort_order']);
        });
        $this->check('media', 'type', "type = 'gambar'");
        $this->check('media', 'owner', '(owner_type is null) = (owner_id is null) and (owner_type is null) = (sort_order is null)');
        $this->check('media', 'owner_type', "owner_type in ('thread', 'listing')");
        // Thread memuat paling banyak 5 foto.
        $this->check('media', 'thread_photos', "owner_type <> 'thread' or sort_order between 1 and 5");
        $this->check('media', 'processing', "processing_status in ('diproses', 'siap', 'gagal')");

        // Nilai awal. Pusat menggantinya dengan baris baru, bukan dengan mengubah kode.
        foreach ([
            'forum.max_reply_depth' => 3,
            'forum.duplicate_title_hours' => 24,
            'forum.public_hide_reports' => 3,
            'listing.expiry_days' => 30,
            'listing.max_photos' => 5,
            'media.max_kb' => 5120,
            'media.url_ttl_minutes' => 30,
            'community.rules_version' => '1',
            'community.rules' => [
                'Dilarang menjual barang KW yang diklaim original.',
                'Dilarang spam thread, listing duplikat, dan judul clickbait yang tidak sesuai isi.',
                'Harga wajib dicantumkan pada listing jual.',
                'Foto harus foto asli barang, bukan dari internet tanpa izin.',
                'Dilarang konten kasar, pornografi, judi, dan penipuan.',
            ],
            'community.blocked_words' => ['judi online', 'slot gacor', 'bokep'],
        ] as $key => $value) {
            DB::table('rule_settings')->insertOrIgnore(['key' => $key, 'value' => json_encode($value), 'effective_from' => '2026-01-01']);
        }
    }

    public function down(): void
    {
        foreach (['media', 'listings', 'reactions', 'posts', 'threads', 'forum_categories'] as $name) {
            Schema::dropIfExists($name);
        }
        // rule_settings hanya bertambah; nilai awalnya ikut hilang bersama tabelnya.
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }
};
