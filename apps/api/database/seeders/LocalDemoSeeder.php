<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Dues\Actions\GenerateDues;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Governance\Actions\BoardService;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Role;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Actions\JoinChapter;
use App\Modules\Membership\Actions\RecordPrivater;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Data fiktif untuk local saja. Jangan isi data orang sungguhan. */
class LocalDemoSeeder extends Seeder
{
    /** Password akun contoh. Hanya berlaku di database local. */
    public const PASSWORD = 'contoh-lokal-123';

    public function run(): void
    {
        if (! app()->environment('local')) {
            return;
        }

        DB::transaction(function () {
            $regional = $this->organization('Regional Contoh Barat', 'regional', Organization::national());
            $chapter = $this->organization('Chapter Contoh A', 'chapter', $regional);
            $this->organization('Chapter Contoh B', 'chapter', $regional);

            $this->account('baru@example.test', 'Akun Tanpa Keanggotaan');
            $this->account('calonketua@example.test', 'Calon Ketua Contoh');

            $member = $this->member($this->account('anggota@example.test', 'Anggota Contoh'), 'anggota_chapter', 'DEMO-0001');
            if (! $member->activeMembership()->exists()) {
                app(JoinChapter::class)->handle($member, $chapter, Carbon::parse('2026-01-15'));
                $member->motorcycles()->create(['variant' => 'Nouvo Z', 'year' => 2010, 'color' => 'Biru']);
            }

            $privater = $this->member($this->account('privater@example.test', 'Privater Contoh'), 'privater', 'DEMO-0002');
            if (! $privater->activeMembership()->exists()) {
                app(RecordPrivater::class)->handle($privater, Carbon::parse('2026-02-01'));
            }

            $this->board($regional, $chapter, $member, $privater);
            $this->finance($regional, $chapter, $member, $privater);
            $this->forum($chapter);
        });
    }

    /** Pengurus contoh: pusat, regional, dan dua chapter, dengan nama jabatan bebas. */
    private function board(Organization $regional, Organization $chapter, MemberProfile $member, MemberProfile $privater): void
    {
        $admin = $this->account('admin@example.test', 'Admin Sistem Contoh');
        SystemAdmin::query()->firstOrCreate(['user_id' => $admin->id], ['granted_at' => now()]);

        if (Term::query()->exists()) {
            return;
        }

        $chapterB = Organization::query()->where('name', 'Chapter Contoh B')->sole();
        $headB = $this->member($this->account('ketuab@example.test', 'Ketua Chapter B Contoh'), 'anggota_chapter', 'DEMO-0003');
        if (! $headB->activeMembership()->exists()) {
            app(JoinChapter::class)->handle($headB, $chapterB, Carbon::parse('2026-01-15'));
        }

        // Tanggal relatif agar contoh tidak kedaluwarsa.
        $current = [
            'name' => 'Periode Contoh', 'starts_on' => now()->subMonths(6)->toDateString(),
            'ends_on' => now()->addYears(2)->toDateString(),
        ];
        $boards = app(BoardService::class);

        $history = Term::query()->create([
            'organization_id' => $chapter->id, 'name' => 'Periode Lama', 'status' => 'selesai',
            'starts_on' => now()->subYears(3)->toDateString(), 'ends_on' => now()->subYear()->toDateString(),
        ]);
        $old = Position::query()->create([
            'organization_id' => $chapter->id, 'organization_type' => 'chapter', 'name' => 'Humas Lama', 'level' => 'inti',
        ]);
        BoardAssignment::query()->create([
            'organization_id' => $chapter->id, 'term_id' => $history->id, 'position_id' => $old->id,
            'member_profile_id' => $member->id, 'status' => 'selesai',
            'starts_on' => $history->starts_on, 'ends_on' => $history->ends_on,
        ]);

        foreach ([
            [Organization::national(), $privater, 'Ketua Umum'],
            [$regional, $member, 'Koordinator Wilayah'],
            [$chapter, $member, 'Kepala Suku'],
            [$chapterB, $headB, 'Ketua'],
        ] as [$organization, $head, $title]) {
            $boards->appointHead($organization, [
                'member_number' => $head->member_number, 'position_name' => $title,
                'mandate_basis' => 'Data contoh', 'term' => $current,
            ], $admin);
        }
    }

    /** Rekening, tarif, bendahara, dan tagihan contoh. Nomor rekeningnya fiktif. */
    private function finance(Organization $regional, Organization $chapter, MemberProfile $member, MemberProfile $privater): void
    {
        $national = Organization::national();

        foreach ([[$national, '0000000001'], [$regional, '0000000002'], [$chapter, '0000000003']] as [$organization, $number]) {
            FinancialAccount::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'type' => 'umum', 'status' => 'aktif'],
                [
                    'organization_type' => $organization->type->value, 'name' => 'Kas umum',
                    'bank_name' => 'Bank Contoh', 'account_number' => $number, 'account_holder' => 'Rekening Contoh',
                    // Saldo awal contoh; hanya bisa diisi saat kas dibuat.
                    'opening_balance' => 5_000_000,
                ],
            );
        }

        foreach ([
            [$chapter, InvoicePurpose::Renewal, 50_000, false],
            [$national, InvoicePurpose::Renewal, 15_000, false],
            [$regional, InvoicePurpose::ChapterAnnualDue, 100_000, true],
            [$chapter, InvoicePurpose::MemberRegistration, 25_000, false],
            [$national, InvoicePurpose::MemberRegistration, 15_000, false],
            [$regional, InvoicePurpose::ChapterRegistration, 200_000, false],
        ] as [$organization, $purpose, $amount, $partial]) {
            FeeSchedule::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'purpose' => $purpose->value, 'effective_from' => '2026-01-01'],
                ['amount' => $amount, 'period_unit' => $organization->is($national) ? 'bulan' : 'tahun', 'allows_partial' => $partial],
            );
        }

        // Bendahara contoh di tiap tingkat.
        foreach ([
            [$chapter, 'bendahara_chapter', 'bendahara@example.test', 'DEMO-0004', $chapter],
            [$regional, 'bendahara_regional', 'bendaharareg@example.test', 'DEMO-0005', $chapter],
            [$national, 'bendahara_pusat', 'bendaharapusat@example.test', 'DEMO-0006', $chapter],
        ] as [$organization, $role, $email, $number, $home]) {
            $profile = $this->member($this->account($email, 'Bendahara Contoh '.$organization->type->value), 'anggota_chapter', $number);
            if (! $profile->activeMembership()->exists()) {
                app(JoinChapter::class)->handle($profile, $home, Carbon::parse('2026-01-15'));
            }

            $term = Term::query()->where('organization_id', $organization->id)->where('status', 'aktif')->first();
            $position = Position::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'name' => 'Pemegang Kas Contoh'],
                ['organization_type' => $organization->type->value, 'level' => 'inti', 'role_id' => Role::query()->where('code', $role)->sole()->id],
            );
            if ($term !== null && ! BoardAssignment::query()->where('position_id', $position->id)->exists()) {
                app(BoardService::class)->assign($term, [
                    'position_id' => $position->id, 'member_number' => $number,
                ], User::findByEmail('admin@example.test'));
            }
        }

        // Voting butuh minimal tiga pengurus inti di pusat dan regional.
        foreach ([[$regional, 'DEMO-0007', 'sekretarisreg@example.test'], [$national, 'DEMO-0008', 'sekretarispusat@example.test']] as [$organization, $number, $email]) {
            $profile = $this->member($this->account($email, 'Sekretaris Contoh '.$organization->type->value), 'anggota_chapter', $number);
            if (! $profile->activeMembership()->exists()) {
                app(JoinChapter::class)->handle($profile, $chapter, Carbon::parse('2026-01-15'));
            }
            $term = Term::query()->where('organization_id', $organization->id)->where('status', 'aktif')->first();
            $position = Position::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'name' => 'Sekretaris Contoh'],
                ['organization_type' => $organization->type->value, 'level' => 'inti'],
            );
            if ($term !== null && ! BoardAssignment::query()->where('position_id', $position->id)->exists()) {
                app(BoardService::class)->assign($term, [
                    'position_id' => $position->id, 'member_number' => $number,
                ], User::findByEmail('admin@example.test'));
            }
        }

        $this->dues($national, $regional, $chapter, $privater);

        $issue = app(IssueInvoice::class);
        $issue->handle($chapter, $member, InvoicePurpose::Renewal, 'contoh', $member->id, "contoh-anggota-{$member->id}");
        $issue->handle($national, $privater, InvoicePurpose::Renewal, 'contoh', $privater->id, "contoh-privater-{$privater->id}");
        $issue->handle($regional, $chapter, InvoicePurpose::ChapterAnnualDue, 'contoh', $chapter->id, "contoh-chapter-{$chapter->id}");
    }

    /** Kategori forum contoh: publik, khusus anggota, dan khusus satu chapter. */
    private function forum(Organization $chapter): void
    {
        foreach ([
            [Organization::national(), 'Info Umum', 'publik'],
            [Organization::national(), 'Obrolan Nasional', 'anggota'],
            [$chapter, 'Kopdar Chapter', 'chapter'],
        ] as [$organization, $name, $visibility]) {
            ForumCategory::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'name' => $name],
                ['organization_type' => $organization->type->value, 'visibility' => $visibility],
            );
        }
    }

    /** Tarif iuran contoh, privater yang sudah membayar sampai bulan depan, dan tagihan periode berjalan. */
    private function dues(Organization $national, Organization $regional, Organization $chapter, MemberProfile $privater): void
    {
        foreach ([
            [$national, InvoicePurpose::ChapterAnnualDue, null, 100_000, []],
            [$national, InvoicePurpose::RegionalMonthlyDue, $regional->id, 300_000, ['period_unit' => 'bulan']],
            [$chapter, InvoicePurpose::Renewal, null, 50_000, ['is_mandatory' => true, 'effective_from' => '2026-02-01']],
        ] as [$organization, $purpose, $subject, $amount, $extra]) {
            FeeSchedule::query()->firstOrCreate(
                [
                    'organization_id' => $organization->id, 'purpose' => $purpose->value,
                    'subject_organization_id' => $subject, 'effective_from' => $extra['effective_from'] ?? '2026-01-01',
                ],
                $extra + ['amount' => $amount, 'period_unit' => 'tahun'],
            );
        }

        $privater->activeMembership()->whereNull('paid_until')->first()?->update(['paid_until' => now()->addDays(5)->toDateString()]);

        foreach (GenerateDues::TYPES as $type) {
            app(GenerateDues::class)->handle($type);
        }
    }

    private function organization(string $name, string $type, Organization $parent): Organization
    {
        return Organization::query()->firstOrCreate(
            ['name' => $name, 'parent_id' => $parent->id],
            ['type' => $type, 'region' => 'Wilayah Contoh', 'status' => 'aktif'],
        );
    }

    private function account(string $email, string $name): User
    {
        return User::findByEmail($email) ?? User::query()->forceCreate([
            'email' => $email, 'name' => $name, 'password' => self::PASSWORD, 'email_verified_at' => now(),
        ]);
    }

    private function member(User $user, string $type, string $number): MemberProfile
    {
        return $user->memberProfile ?? MemberProfile::query()->forceCreate([
            'user_id' => $user->id, 'full_name' => $user->name, 'member_number' => $number,
            'city' => 'Kota Contoh', 'type' => $type, 'status' => 'aktif', 'joined_at' => '2026-01-15',
        ]);
    }
}
