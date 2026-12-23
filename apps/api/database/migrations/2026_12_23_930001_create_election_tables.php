<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pemilihan munas dan musda (Stage 6B). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('elections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->string('organization_type', 16);
            $table->string('forum', 8);
            $table->unsignedBigInteger('target_term_id');
            $table->string('status', 12)->default('draf');
            $table->string('result_method', 20)->nullable();
            foreach (['registration_opens_at', 'registration_closes_at', 'voting_starts_at', 'voting_ends_at'] as $column) {
                $table->timestampTz($column);
            }
            $table->text('minutes')->nullable();
            foreach (['frozen_at', 'closed_at', 'finalized_at', 'dispute_closes_at', 'ratified_at', 'held_at'] as $column) {
                $table->timestampTz($column)->nullable();
            }
            $table->foreignId('previous_election_id')->nullable()->constrained('elections')->restrictOnDelete();
            $table->foreignId('root_election_id')->nullable()->index()->constrained('elections')->restrictOnDelete();
            $table->jsonb('excluded_chapters')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['id', 'organization_id']);
            $table->foreign(['organization_id', 'organization_type'], 'elections_organization_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
            $table->foreign(['target_term_id', 'organization_id'], 'elections_term_foreign')
                ->references(['id', 'organization_id'])->on('terms')->restrictOnDelete();
        });
        DB::statement("alter table elections add constraint elections_forum_check check ((organization_type = 'nasional' and forum = 'munas') or (organization_type = 'regional' and forum = 'musda'))");
        DB::statement("alter table elections add constraint elections_status_check check (status in ('draf', 'pendaftaran', 'voting', 'selesai', 'disahkan'))");
        DB::statement('alter table elections add constraint elections_schedule_check check (registration_opens_at < registration_closes_at and voting_starts_at < voting_ends_at)');
        DB::statement("alter table elections add constraint elections_method_check check (result_method is null or result_method in ('suara_terbanyak', 'mufakat'))");
        // Satu pemilihan yang sedang berproses per organisasi; yang 'selesai' boleh punya pemilihan lanjutan.
        DB::statement("create unique index elections_one_running on elections (organization_id) where status in ('draf', 'pendaftaran', 'voting')");

        Schema::create('election_positions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('position_id');
            $table->boolean('is_head');
            $table->string('method', 20)->nullable();
            $table->string('state', 20)->default('menunggu');
            $table->unsignedBigInteger('winner_candidate_id')->nullable();
            $table->text('consensus_note')->nullable();

            $table->unique(['election_id', 'position_id']);
            $table->foreign(['election_id', 'organization_id'], 'election_positions_election_foreign')
                ->references(['id', 'organization_id'])->on('elections')->cascadeOnDelete();
            $table->foreign(['position_id', 'organization_id', 'is_head'], 'election_positions_position_foreign')
                ->references(['id', 'organization_id', 'is_head'])->on('positions')->restrictOnDelete();
        });
        DB::statement("alter table election_positions add constraint election_positions_state_check check (state in ('menunggu', 'ditetapkan', 'menunggu_mufakat', 'mufakat_gagal', 'diteruskan', 'diulang'))");
        DB::statement("alter table election_positions add constraint election_positions_method_check check (method is null or method in ('suara_terbanyak', 'mufakat'))");
        DB::statement("alter table election_positions add constraint election_positions_winner_check check ((state <> 'ditetapkan') or (winner_candidate_id is not null and method is not null))");

        Schema::create('election_committees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('election_id')->constrained()->restrictOnDelete();
            $table->foreignId('member_profile_id')->index()->constrained()->restrictOnDelete();
            $table->string('role', 12);
            $table->foreignId('appointed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('sk_document_id')->constrained('org_documents')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['election_id', 'member_profile_id']);
        });
        DB::statement("alter table election_committees add constraint election_committees_role_check check (role in ('ketua', 'sekretaris', 'bendahara', 'anggota'))");
        DB::statement("create unique index election_committees_one_chair on election_committees (election_id) where role = 'ketua'");

        Schema::create('candidates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('position_id');
            $table->foreignId('member_profile_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('chapter_id')->constrained('organizations')->restrictOnDelete();
            $table->text('vision');
            $table->text('mission');
            $table->string('status', 16)->default('terdaftar');
            $table->string('screening_status', 12)->default('menunggu');
            $table->text('screening_note')->nullable();
            $table->foreignId('nominated_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('screened_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('screened_at')->nullable();
            $table->timestampTz('consented_at')->nullable();
            $table->timestampTz('declined_at')->nullable();
            $table->timestampsTz();

            $table->unique(['election_id', 'member_profile_id']);
            $table->unique(['id', 'election_id', 'position_id']);
            $table->foreign(['election_id', 'position_id'], 'candidates_position_foreign')
                ->references(['election_id', 'position_id'])->on('election_positions')->restrictOnDelete();
        });
        DB::statement("alter table candidates add constraint candidates_status_check check (status in ('terdaftar', 'calon_tunggal', 'terpilih', 'tidak_terpilih'))");
        DB::statement("alter table candidates add constraint candidates_screening_check check (screening_status in ('menunggu', 'lolos', 'tidak_lolos'))");
        DB::statement("alter table candidates add constraint candidates_reason_check check (screening_status <> 'tidak_lolos' or length(btrim(coalesce(screening_note, ''))) > 0)");
        DB::statement("alter table candidates add constraint candidates_consent_check check (screening_status <> 'lolos' or consented_at is not null)");
        DB::statement('alter table candidates add constraint candidates_screener_check check (screened_by is null or screened_by <> nominated_by)');

        Schema::create('election_voters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('election_id')->constrained()->restrictOnDelete();
            $table->foreignId('chapter_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('regional_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('head_member_profile_id')->constrained('member_profiles')->restrictOnDelete();
            $table->foreignId('head_user_id')->index()->constrained('users')->restrictOnDelete();

            $table->unique(['election_id', 'chapter_id']);
            $table->unique(['id', 'election_id']);
        });

        Schema::create('votes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('position_id');
            $table->unsignedBigInteger('election_voter_id');
            $table->unsignedBigInteger('candidate_id');
            $table->timestampTz('created_at')->useCurrent();

            // Satu chapter satu suara per jabatan, ditegakkan di sini.
            $table->unique(['election_id', 'position_id', 'election_voter_id'], 'votes_one_per_chapter');
            $table->foreign(['election_voter_id', 'election_id'], 'votes_voter_foreign')
                ->references(['id', 'election_id'])->on('election_voters')->restrictOnDelete();
            $table->foreign(['candidate_id', 'election_id', 'position_id'], 'votes_candidate_foreign')
                ->references(['id', 'election_id', 'position_id'])->on('candidates')->restrictOnDelete();
        });

        Schema::create('handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('election_id')->constrained()->restrictOnDelete();
            $table->string('from_name', 200);
            $table->string('to_name', 200);
            $table->string('type', 20);
            $table->date('handed_on');
            $table->text('minutes');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['election_id', 'type']);
        });
        DB::statement("alter table handovers add constraint handovers_type_check check (type in ('ke_panitia', 'ke_pengurus_baru'))");

        Schema::create('term_limits', function (Blueprint $table) {
            $table->id();
            $table->string('organization_type', 16);
            $table->smallInteger('max_consecutive');
            $table->string('source', 200);
            $table->date('effective_from');

            $table->unique(['organization_type', 'effective_from']);
        });
        DB::statement('alter table term_limits add constraint term_limits_max_check check (max_consecutive > 0)');
        foreach (['nasional', 'regional'] as $type) {
            DB::table('term_limits')->insert([
                'organization_type' => $type, 'max_consecutive' => 2, 'source' => 'Dua periode berturut-turut atau sesuai AD/ART', 'effective_from' => '2000-01-01',
            ]);
        }

        Schema::table('board_assignments', function (Blueprint $table) {
            $table->foreign('election_id')->references('id')->on('elections')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            create or replace function election_records_frozen() returns trigger language plpgsql as $$
            begin
                raise exception '% hanya bertambah', tg_table_name;
            end $$;
            create trigger election_voters_frozen before update or delete on election_voters
                for each row execute function election_records_frozen();
            create trigger votes_frozen before update or delete on votes
                for each row execute function election_records_frozen();
            create trigger handovers_frozen before update or delete on handovers
                for each row execute function election_records_frozen();
            SQL);
    }

    public function down(): void
    {
        Schema::table('board_assignments', fn (Blueprint $table) => $table->dropForeign(['election_id']));
        foreach (['term_limits', 'handovers', 'votes', 'election_voters', 'candidates', 'election_committees', 'election_positions', 'elections'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('drop function if exists election_records_frozen()');
    }
};
