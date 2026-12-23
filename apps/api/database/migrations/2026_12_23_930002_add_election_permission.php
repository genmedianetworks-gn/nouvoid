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
        'chapter_heads.screen', 'chapter_heads.moderate', 'documents.manage', 'decisions.record', 'appeals.review',
    ];

    public function up(): void
    {
        $this->permissions([...self::BEFORE, 'elections.organize']);
        // Lama masa sanggah hasil pemilihan (keputusan 6B-11).
        DB::table('rule_settings')->insertOrIgnore(['key' => 'elections.dispute_days', 'value' => json_encode(3), 'effective_from' => '2026-01-01']);
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'elections.organize')->delete();
        $this->permissions(self::BEFORE);
    }

    private function permissions(array $codes): void
    {
        $list = "'".implode("', '", $codes)."'";
        DB::statement('alter table role_permissions drop constraint role_permissions_permission_check');
        DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in ({$list}))");
    }
};
