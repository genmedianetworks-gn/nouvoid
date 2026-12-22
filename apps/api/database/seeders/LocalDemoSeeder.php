<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Governance\Actions\BoardService;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Position;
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
