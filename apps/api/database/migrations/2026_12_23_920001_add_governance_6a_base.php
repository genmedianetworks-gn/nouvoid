<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Dewan pengawas, izin Stage 6A, dan sambungan penugasan (pengganti antar waktu, pemilihan 6B). */
return new class extends Migration
{
    private const BEFORE = [
        'org.view_status_reason', 'units.manage', 'positions.manage', 'terms.manage', 'assignments.manage', 'chapter_heads.recognize',
        'members.manage', 'payments.verify', 'cash.record', 'reports.publish', 'partners.review_documents', 'partners.approve_material',
        'org_bills.pay', 'member_registrations.decide', 'chapter_registrations.screen', 'chapter_registrations.moderate', 'members.view',
        'dues.manage', 'content.moderate', 'forum_categories.manage', 'partners.local_input', 'partners.revoke', 'events.manage', 'merchandise.sell',
    ];

    private const ADDED = ['chapter_heads.screen', 'chapter_heads.moderate', 'documents.manage', 'decisions.record', 'appeals.review'];

    public function up(): void
    {
        $this->permissions([...self::BEFORE, ...self::ADDED]);
        $this->functions("'mitra', 'keuangan', 'acara', 'lainnya', 'pengawas'");

        Schema::table('board_assignments', function (Blueprint $table) {
            // Diisi Stage 6B; foreign key menyusul bersama tabel elections.
            $table->unsignedBigInteger('election_id')->nullable();
            $table->foreignId('replaces_assignment_id')->nullable()->unique()->constrained('board_assignments')->restrictOnDelete();
        });
        $this->historyGuard('old.election_id, old.replaces_assignment_id', 'new.election_id, new.replaces_assignment_id');

        DB::table('rule_settings')->insertOrIgnore(['key' => 'appeals.deadline_days', 'value' => json_encode(14), 'effective_from' => '2026-01-01']);
    }

    public function down(): void
    {
        $this->historyGuard('', '');
        Schema::table('board_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replaces_assignment_id');
            $table->dropColumn('election_id');
        });
        DB::table('role_permissions')->whereIn('permission', self::ADDED)->delete();
        $this->permissions(self::BEFORE);
        // Jabatan dan unit pengawas yang sudah dipakai dipertahankan, tanpa izin.
        DB::table('positions')->whereIn('role_id', DB::table('roles')->where('code', 'dewan_pengawas')->select('id'))->update(['role_id' => null]);
        DB::table('org_units')->where('function', 'pengawas')->update(['function' => 'lainnya']);
        DB::table('roles')->where('code', 'dewan_pengawas')->delete();
        $this->functions("'mitra', 'keuangan', 'acara', 'lainnya'");
    }

    private function permissions(array $codes): void
    {
        $list = "'".implode("', '", $codes)."'";
        DB::statement('alter table role_permissions drop constraint role_permissions_permission_check');
        DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in ({$list}))");
    }

    private function functions(string $list): void
    {
        foreach (['org_units' => ['org_units_function_check', 'function'], 'roles' => ['roles_unit_function_check', 'unit_function']] as $table => [$name, $column]) {
            DB::statement("alter table {$table} drop constraint {$name}");
            DB::statement("alter table {$table} add constraint {$name} check ({$column} in ({$list}))");
        }
    }

    private function historyGuard(string $old, string $new): void
    {
        $old = $old === '' ? '' : ", {$old}";
        $new = $new === '' ? '' : ", {$new}";
        DB::unprepared(<<<SQL
            create or replace function board_assignments_keep_history() returns trigger language plpgsql as \$\$
            begin
                if tg_op = 'UPDATE' and (old.organization_id, old.term_id, old.position_id, old.is_head, old.member_profile_id, old.starts_on{$old})
                    is not distinct from (new.organization_id, new.term_id, new.position_id, new.is_head, new.member_profile_id, new.starts_on{$new}) then
                    return new;
                end if;
                raise exception 'riwayat board_assignments tidak boleh dihapus atau diganti';
            end \$\$;
            SQL);
    }
};
