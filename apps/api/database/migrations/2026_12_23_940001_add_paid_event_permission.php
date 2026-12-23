<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BEFORE = [
        'org.view_status_reason', 'units.manage', 'positions.manage', 'terms.manage', 'assignments.manage', 'chapter_heads.recognize',
        'members.manage', 'payments.verify', 'cash.record', 'reports.publish', 'partners.review_documents', 'partners.approve_material',
        'org_bills.pay', 'member_registrations.decide', 'chapter_registrations.screen', 'chapter_registrations.moderate', 'members.view',
        'dues.manage', 'content.moderate', 'forum_categories.manage', 'partners.local_input', 'partners.revoke', 'events.manage', 'merchandise.sell',
        'chapter_heads.screen', 'chapter_heads.moderate', 'documents.manage', 'decisions.record', 'appeals.review', 'elections.organize',
    ];

    public function up(): void
    {
        $this->permissions([...self::BEFORE, 'events.approve_paid']);
        DB::table('rule_settings')->insertOrIgnore(['key' => 'tickets.max_unpaid', 'value' => json_encode(3), 'effective_from' => '2026-01-01']);
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'events.approve_paid')->delete();
        $this->permissions(self::BEFORE);
    }

    private function permissions(array $codes): void
    {
        $list = "'".implode("', '", $codes)."'";
        DB::statement('alter table role_permissions drop constraint role_permissions_permission_check');
        DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in ({$list}))");
    }
};
