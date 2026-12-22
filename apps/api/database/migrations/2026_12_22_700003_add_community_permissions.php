<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BEFORE = [
        'org.view_status_reason', 'units.manage', 'positions.manage', 'terms.manage', 'assignments.manage',
        'chapter_heads.recognize', 'members.manage', 'payments.verify', 'cash.record', 'reports.publish',
        'partners.review_documents', 'partners.approve_material', 'org_bills.pay',
        'member_registrations.decide', 'chapter_registrations.screen', 'chapter_registrations.moderate', 'members.view',
        'dues.manage',
    ];

    private const ADDED = ['content.moderate', 'forum_categories.manage'];

    public function up(): void
    {
        $this->replaceCheck([...self::BEFORE, ...self::ADDED]);
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', self::ADDED)->delete();
        $this->replaceCheck(self::BEFORE);
    }

    private function replaceCheck(array $codes): void
    {
        $list = "'".implode("', '", $codes)."'";
        DB::statement('alter table role_permissions drop constraint role_permissions_permission_check');
        DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in ({$list}))");
    }
};
