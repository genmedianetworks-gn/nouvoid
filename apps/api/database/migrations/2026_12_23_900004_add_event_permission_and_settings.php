<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BEFORE = [
        'org.view_status_reason', 'units.manage', 'positions.manage', 'terms.manage', 'assignments.manage', 'chapter_heads.recognize', 'members.manage', 'payments.verify', 'cash.record', 'reports.publish', 'partners.review_documents', 'partners.approve_material', 'org_bills.pay', 'member_registrations.decide', 'chapter_registrations.screen', 'chapter_registrations.moderate', 'members.view', 'dues.manage', 'content.moderate', 'forum_categories.manage', 'partners.local_input', 'partners.revoke',
    ];

    public function up(): void
    {
        $this->replaceCheck([...self::BEFORE, 'events.manage']);
        DB::table('rule_settings')->insertOrIgnore(['key' => 'events.guest_retention_days', 'value' => json_encode(90), 'effective_from' => '2026-01-01']);
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'events.manage')->delete();
        // rule_settings hanya bertambah; nilai awalnya ikut hilang bersama tabelnya.
        $this->replaceCheck(self::BEFORE);
    }

    private function replaceCheck(array $codes): void
    {
        $list = "'".implode("', '", $codes)."'";
        DB::statement('alter table role_permissions drop constraint role_permissions_permission_check');
        DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in ({$list}))");
    }
};
