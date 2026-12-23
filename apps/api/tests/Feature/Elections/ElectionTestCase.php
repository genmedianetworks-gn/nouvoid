<?php

namespace Tests\Feature\Elections;

use App\Models\User;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Documents\OrgDocument;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Governance\Stage6TestCase;

/**
 * Data dasar pemilihan. "Sekarang" 22-12-2026 10.00 WIB; pendaftaran sampai 27-12,
 * pemungutan 28-12 08.00 sampai 29-12 17.00.
 */
abstract class ElectionTestCase extends Stage6TestCase
{
    protected User $supervisor;

    protected User $chairNational;

    protected User $headWest;

    protected User $headA;

    protected User $headB;

    protected User $headEast;

    /** @var array<int, array{ketua: User, bendahara: User, anggota: User}> panitia per organisasi */
    protected array $committees = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->supervisor = $this->supervisor();
        $this->chairNational = $this->officer($this->national, 'ketua_pusat');
        $this->headWest = $this->officer($this->west, 'ketua_regional');
        $this->officer($this->east, 'ketua_regional');
        $this->headA = $this->officer($this->chapterA, 'ketua_chapter');
        $this->headB = $this->officer($this->chapterB, 'ketua_chapter');
        $this->headEast = $this->officer($this->chapterEast, 'ketua_chapter');
    }

    protected function at(string $moment): void
    {
        Carbon::setTestNow("{$moment} Asia/Jakarta");
    }

    protected function headPosition(Organization $organization): Position
    {
        return Position::query()->where('organization_id', $organization->id)->where('is_head', true)->sole();
    }

    protected function sk(Organization $organization): OrgDocument
    {
        static $number = 0;
        $number++;

        return OrgDocument::query()->create([
            'organization_id' => $organization->id, 'type' => 'sk', 'title' => "SK Contoh {$number}", 'version' => (string) $number,
            'issued_on' => '2026-12-01', 'disk' => 'local', 'path' => "documents/sk-{$number}.pdf", 'mime' => 'application/pdf',
            'size_bytes' => 10, 'sha256' => str_repeat('a', 64), 'visibility' => 'anggota', 'status' => 'berlaku',
            'uploaded_by' => $this->chairNational->id, 'published_by' => $this->chairNational->id, 'published_at' => now(),
        ]);
    }

    /** Siapa yang boleh membuat pemilihan organisasi ini. */
    protected function organizer(Organization $organization): User
    {
        return $organization->is($this->national) ? $this->supervisor : $this->chairNational;
    }

    protected function electionData(array $overrides = []): array
    {
        return $overrides + [
            'target_term' => ['name' => '2029-2031', 'starts_on' => '2029-01-01', 'ends_on' => '2031-12-31'],
            'registration_opens_at' => '2026-12-22T09:00:00+07:00', 'registration_closes_at' => '2026-12-27T23:59:00+07:00',
            'voting_starts_at' => '2026-12-28T08:00:00+07:00', 'voting_ends_at' => '2026-12-29T17:00:00+07:00',
        ];
    }

    protected function createElection(Organization $organization, array $overrides = []): int
    {
        return $this->api($this->organizer($organization), 'POST', "/organizations/{$organization->id}/elections", $this->electionData($overrides))
            ->assertCreated()->json('data.id');
    }

    /** Ketua, bendahara, dan seorang anggota panitia dari chapter di wilayah organisasi. */
    protected function formCommittee(int $election, Organization $organization): array
    {
        $home = $organization->is($this->east) ? $this->chapterEast : $this->chapterA;
        $people = ['ketua' => $this->member($home), 'bendahara' => $this->member($home), 'anggota' => $this->member($home)];

        $this->api($this->organizer($organization), 'POST', "/elections/{$election}/committee", [
            'sk_document_id' => $this->sk($organization)->id,
            'members' => collect($people)->map(fn (MemberProfile $m, string $role) => ['member_number' => $m->member_number, 'role' => $role])->values()->all(),
        ])->assertOk();

        return $this->committees[$organization->id] = array_map(fn (MemberProfile $m) => $m->user, $people);
    }

    /** Pemilihan dengan panitia dan pendaftaran terbuka. */
    protected function registrationElection(Organization $organization, array $overrides = []): int
    {
        $election = $this->createElection($organization, $overrides);
        $committee = $this->formCommittee($election, $organization);
        $this->api($committee['ketua'], 'POST', "/elections/{$election}/open-registration")->assertOk();

        return $election;
    }

    protected function nominate(User $by, int $election, Position $position, MemberProfile $member): TestResponse
    {
        return $this->api($by, 'POST', "/elections/{$election}/candidates", [
            'member_number' => $member->member_number, 'position_id' => $position->id, 'vision' => 'Visi', 'mission' => 'Misi',
        ]);
    }

    /** Calon yang sudah bersedia dan lolos screening; mengembalikan id candidates. */
    protected function candidate(int $election, Organization $organization, ?MemberProfile $member = null, ?Position $position = null): int
    {
        $committee = $this->committees[$organization->id];
        $member ??= $this->member($organization->is($this->east) ? $this->chapterEast : $this->chapterB);
        $id = $this->nominate($committee['anggota'], $election, $position ?? $this->headPosition($organization), $member)
            ->assertCreated()->json('data.id');
        $this->api($member->user, 'POST', "/candidates/{$id}/consent", ['decision' => 'bersedia'])->assertOk();
        $this->api($committee['bendahara'], 'POST', "/candidates/{$id}/screen", ['decision' => 'lolos'])->assertOk();

        return $id;
    }

    protected function handover(int $election, Organization $organization, string $type = 'ke_panitia'): TestResponse
    {
        return $this->api($this->committees[$organization->id]['ketua'], 'POST', "/elections/{$election}/handovers", [
            'type' => $type, 'handed_on' => now('Asia/Jakarta')->toDateString(), 'minutes' => 'Berita acara contoh.',
        ]);
    }

    protected function openVoting(int $election, Organization $organization): TestResponse
    {
        return $this->api($this->committees[$organization->id]['ketua'], 'POST', "/elections/{$election}/open-voting");
    }

    /** Sertijab ke panitia lalu pemungutan dibuka pada jadwalnya. */
    protected function startVoting(int $election, Organization $organization): void
    {
        $this->handover($election, $organization)->assertCreated();
        $this->at('2026-12-28 09:00:00');
        $this->openVoting($election, $organization)->assertOk();
    }

    protected function vote(User $voter, int $election, int $candidate, Position $position): TestResponse
    {
        return $this->api($voter, 'POST', "/elections/{$election}/votes", ['position_id' => $position->id, 'candidate_id' => $candidate]);
    }

    protected function closeVoting(int $election, Organization $organization): TestResponse
    {
        $this->at('2026-12-29 18:00:00');

        return $this->api($this->committees[$organization->id]['ketua'], 'POST', "/elections/{$election}/close-voting");
    }

    protected function results(?User $user, int $election): TestResponse
    {
        return $this->api($user, 'GET', "/elections/{$election}/results");
    }

    protected function consensus(int $election, Organization $organization, Position $position, ?int $candidate): TestResponse
    {
        return $this->api($this->committees[$organization->id]['ketua'], 'POST', "/elections/{$election}/consensus", [
            'position_id' => $position->id, 'note' => 'Hasil mufakat peserta.',
        ] + ($candidate === null ? ['failed' => true] : ['candidate_id' => $candidate]));
    }

    protected function finalize(int $election, Organization $organization): TestResponse
    {
        return $this->api($this->committees[$organization->id]['ketua'], 'POST', "/elections/{$election}/finalize", [
            'minutes' => 'Berita acara penghitungan suara.',
        ]);
    }

    protected function ratify(int $election, Organization $organization, ?User $by = null): TestResponse
    {
        return $this->api($by ?? $this->committees[$organization->id]['ketua'], 'POST', "/elections/{$election}/ratify");
    }

    /**
     * Pemilihan yang hasilnya sudah ditetapkan, dengan satu pemenang suara terbanyak.
     *
     * @return array{int, int, int} id pemilihan, calon menang, calon kalah
     */
    protected function finalizedElection(Organization $organization, array $overrides = []): array
    {
        $this->at('2026-12-22 10:00:00');
        $election = $this->registrationElection($organization, $overrides);
        $winner = $this->candidate($election, $organization);
        $loser = $this->candidate($election, $organization);
        $this->startVoting($election, $organization);
        $voter = $organization->is($this->east) ? $this->headEast : $this->headA;
        $this->vote($voter, $election, $winner, $this->headPosition($organization))->assertCreated();
        $this->closeVoting($election, $organization)->assertOk();
        $this->finalize($election, $organization)->assertOk();

        return [$election, $winner, $loser];
    }

    /** Lewat masa sanggah 3 hari sesudah ditetapkan 29-12 18.00. */
    protected function afterDisputeWindow(): void
    {
        $this->at('2027-01-02 09:00:00');
    }

    protected function term_id(Organization $organization, string $status): ?int
    {
        return Term::query()->where('organization_id', $organization->id)->where('status', $status)->value('id');
    }
}
