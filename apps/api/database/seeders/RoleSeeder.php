<?php

namespace Database\Seeders;

use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Hanya role dan izinnya. Nama jabatan tidak di-seed: tiap organisasi menamainya sendiri. */
class RoleSeeder extends Seeder
{
    private const OWN = 'sendiri';

    private const CHILD = 'anak';

    private const DESCENDANT = 'turunan';

    public function run(): void
    {
        DB::transaction(function () {
            foreach ($this->roles() as $code => [$name, $type, $grants, $extra]) {
                $role = Role::query()->updateOrCreate(['code' => $code], [
                    'name' => $name, 'organization_type' => $type,
                    'is_head' => $extra['head'] ?? false, 'unit_function' => $extra['unit'] ?? null,
                ]);

                DB::table('role_permissions')->where('role_id', $role->id)->delete();

                foreach ($grants as [$permission, $scopes]) {
                    foreach ((array) $scopes as $scope) {
                        DB::table('role_permissions')->insert([
                            'role_id' => $role->id, 'permission' => $permission->value, 'scope' => $scope,
                        ]);
                    }
                }
            }
        });
    }

    private function roles(): array
    {
        $treasurer = [[Permission::VerifyPayments, self::OWN], [Permission::RecordCash, self::OWN], [Permission::SellMerchandise, self::OWN]];
        $decide = [Permission::DecideMemberRegistrations, self::OWN];
        $moderateAll = [Permission::ModerateContent, [self::OWN, self::DESCENDANT]];
        $moderate = [Permission::ModerateContent, self::OWN];
        $categories = [Permission::ManageForumCategories, self::OWN];

        return [
            'ketua_pusat' => ['Ketua pusat', 'nasional', [
                [Permission::ManageUnits, self::OWN],
                [Permission::ManagePositions, self::OWN],
                [Permission::ManageTerms, [self::OWN, self::DESCENDANT]],
                [Permission::ManageAssignments, [self::OWN, self::CHILD]],
                [Permission::RecognizeChapterHead, self::DESCENDANT],
                [Permission::ViewStatusReason, [self::OWN, self::DESCENDANT]],
                [Permission::ManageMembers, self::OWN],
                [Permission::PublishReports, self::OWN],
                [Permission::ModerateChapterRegistrations, self::OWN],
                [Permission::ManageDues, self::OWN],
                [Permission::ManageEvents, self::OWN],
                [Permission::SellMerchandise, self::OWN],
                [Permission::ViewMembers, [self::OWN, self::DESCENDANT]],
                [Permission::ModerateChapterHeads, self::DESCENDANT],
                [Permission::ManageDocuments, self::OWN],
                [Permission::RecordDecisions, self::OWN],
                [Permission::ReviewAppeals, self::OWN],
                // Musda: pusat membuat pemilihan dan menunjuk panitianya.
                [Permission::ManageElections, self::CHILD],
                [Permission::ApprovePaidEvents, self::CHILD],
                $moderateAll, $categories,
            ], ['head' => true]],
            'bendahara_pusat' => ['Bendahara pusat', 'nasional', [...$treasurer, $decide], []],
            'divisi_mitra' => ['Divisi mitra', 'nasional', [
                [Permission::ReviewPartnerDocuments, self::OWN],
                [Permission::ApprovePartnerMaterial, self::OWN],
                [Permission::RevokePartners, self::OWN],
            ], ['unit' => 'mitra']],
            // Badan pengawas: izinnya sendiri, tanpa izin pengurus harian.
            'dewan_pengawas' => ['Dewan pengawas', 'nasional', [
                [Permission::ReviewAppeals, self::OWN],
                [Permission::ManageElections, self::OWN],
            ], ['unit' => 'pengawas']],
            'ketua_regional' => ['Ketua regional', 'regional', [
                [Permission::ManageUnits, self::OWN],
                [Permission::ManagePositions, self::OWN],
                [Permission::ManageTerms, self::CHILD],
                [Permission::ManageAssignments, self::OWN],
                [Permission::RecognizeChapterHead, self::CHILD],
                [Permission::ViewStatusReason, [self::OWN, self::CHILD]],
                [Permission::PublishReports, self::OWN],
                [Permission::PayOrgBills, self::OWN],
                [Permission::ScreenChapterRegistrations, self::OWN],
                [Permission::PartnerLocalInput, self::OWN],
                [Permission::ManageEvents, self::OWN],
                [Permission::ApprovePaidEvents, self::CHILD],
                [Permission::SellMerchandise, self::OWN],
                [Permission::ScreenChapterHeads, self::CHILD],
                [Permission::ManageDocuments, self::OWN],
                [Permission::RecordDecisions, self::OWN],
            ], ['head' => true]],
            'bendahara_regional' => ['Bendahara regional', 'regional', $treasurer, []],
            'ketua_chapter' => ['Ketua chapter', 'chapter', [
                [Permission::ManageUnits, self::OWN],
                [Permission::ManagePositions, self::OWN],
                [Permission::ManageTerms, self::OWN],
                [Permission::ManageAssignments, self::OWN],
                [Permission::VerifyPayments, self::OWN],
                [Permission::PublishReports, self::OWN],
                [Permission::ViewStatusReason, self::OWN],
                [Permission::PayOrgBills, self::OWN],
                [Permission::ManageEvents, self::OWN],
                [Permission::SellMerchandise, self::OWN],
                $decide,
                [Permission::ViewMembers, self::OWN],
                [Permission::ManageDocuments, self::OWN],
                $moderate, $categories,
            ], ['head' => true]],
            'moderator_pusat' => ['Moderator nasional', 'nasional', [$moderateAll], []],
            'moderator_chapter' => ['Moderator chapter', 'chapter', [$moderate], []],
            'bendahara_chapter' => ['Bendahara chapter', 'chapter', [...$treasurer, $decide, [Permission::ViewMembers, self::OWN]], []],
        ];
    }
}
