<?php

namespace App\Console\Commands\Setup;

use App\Models\User;
use App\Modules\Governance\Actions\BoardService;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Role;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Actions\HandlesRegistrations;
use App\Modules\Membership\Actions\JoinChapter;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Data awal produksi: regional, satu chapter pendiri per regional, dan pengurus awalnya, tanpa
 * tagihan. Sekali saja, pada database yang belum punya kepengurusan atau transaksi. Berkasnya
 * diisi di server dan tidak masuk repo.
 */
class LoadFounders extends SetupCommand
{
    use HandlesRegistrations;

    protected $signature = 'ops:load-founders {file : Berkas JSON di server} {--check : Periksa saja, tidak menyimpan} {--by= : Email admin sistem}';

    protected $description = 'Memuat chapter pendiri dan pengurus awal pada database kosong';

    public function handle(): int
    {
        if (! $this->option('check')) {
            return parent::handle();
        }

        // Dijalankan penuh lalu dibatalkan, supaya pemeriksaannya sama dengan yang sungguhan.
        DB::beginTransaction();
        try {
            $result = parent::handle();
        } finally {
            DB::rollBack();
        }
        if ($result === self::SUCCESS) {
            $this->info('Hanya diperiksa. Tidak ada yang disimpan.');
        }

        return $result;
    }

    protected function apply(User $actor): string
    {
        $data = $this->read();
        if (Term::query()->exists() || DB::table('invoices')->exists() || DB::table('ledger_entries')->exists()) {
            throw new DomainError('not_empty', 'Database sudah punya kepengurusan atau transaksi. Perintah ini hanya untuk database awal.');
        }

        $national = Organization::national();
        foreach ($data['regionals'] as $entry) {
            $regional = $this->organizationFor($actor, $national, OrganizationType::Regional, $entry);
            $chapter = $this->organizationFor($actor, $regional, OrganizationType::Chapter, $entry['chapter']);

            // Pengurus regional juga harus anggota chapter di wilayahnya: mereka masuk chapter pendiri.
            $people = [];
            foreach ([[$chapter, $entry['chapter']], [$regional, $entry]] as [$organization, $posts]) {
                foreach (['head', 'treasurer'] as $post) {
                    $people[] = [$organization, $post, $this->member($actor, $posts[$post], $chapter)];
                }
            }
            $this->appoint($actor, $people, $data['term']);
        }

        $posts = [];
        foreach (['head', 'treasurer'] as $post) {
            $user = User::findByEmail($data['national'][$post]['email']);
            $member = $user?->memberProfile()->first()
                ?? throw new DomainError('national_not_member', 'Pengurus pusat harus termasuk anggota salah satu chapter pendiri.');
            $posts[] = [$national, $post, $member];
        }
        $this->appoint($actor, $posts, $data['term']);

        $count = count($data['regionals']);

        return "{$count} regional dan chapter pendiri dimuat. Lanjutkan dengan ops:set-account dan ops:set-tariff.";
    }

    private function read(): array
    {
        $path = (string) $this->argument('file');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data)) {
            throw new DomainError('invalid_file', 'Berkas tidak ada atau bukan JSON yang benar.');
        }

        $rules = [
            'term.name' => ['required', 'string', 'max:100'],
            'term.starts_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now('Asia/Jakarta')->toDateString()],
            'term.ends_on' => ['required', 'date_format:Y-m-d', 'after:'.CarbonImmutable::now('Asia/Jakarta')->toDateString()],
            'regionals' => ['required', 'array', 'min:1'],
        ];
        $people = ['national.head', 'national.treasurer', 'regionals.*.head', 'regionals.*.treasurer', 'regionals.*.chapter.head', 'regionals.*.chapter.treasurer'];
        foreach ($people as $key) {
            $rules += [
                "{$key}.name" => ['required', 'string', 'max:150'],
                "{$key}.email" => ['required', 'email', 'max:190'],
                "{$key}.city" => ['required', 'string', 'max:100'],
            ];
        }
        foreach (['regionals.*', 'regionals.*.chapter'] as $key) {
            $rules += ["{$key}.name" => ['required', 'string', 'max:150', 'distinct'], "{$key}.region" => ['required', 'string', 'max:100']];
        }

        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            throw new DomainError('invalid_file', 'Isian berkas salah: '.implode(', ', array_keys($validator->errors()->toArray())));
        }

        return $data;
    }

    private function organizationFor(User $actor, Organization $parent, OrganizationType $type, array $entry): Organization
    {
        if (Organization::query()->where('parent_id', $parent->id)->where('name', $entry['name'])->exists()) {
            throw new DomainError('organization_exists', "{$entry['name']} sudah ada.");
        }
        $organization = Organization::query()->create([
            'type' => $type, 'parent_id' => $parent->id, 'name' => $entry['name'],
            'region' => $entry['region'], 'status' => OrganizationStatus::Active,
        ]);
        AuditLog::record($actor, 'organization.created', $organization, $organization->id);

        return $organization;
    }

    /** Akun baru tidak punya password yang diketahui siapa pun: pemiliknya membuatnya lewat "lupa password". */
    private function member(User $actor, array $person, Organization $chapter): MemberProfile
    {
        $user = User::findByEmail($person['email']);
        if ($user === null) {
            $user = User::query()->forceCreate([
                'email' => Str::lower($person['email']), 'name' => $person['name'], 'password' => Str::random(40),
            ]);
            AuditLog::record($actor, 'account.created_by_setup', $user, $chapter->id);
        }

        if ($member = $user->memberProfile()->first()) {
            return $member;
        }
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $member = MemberProfile::query()->forceCreate([
            'user_id' => $user->id, 'full_name' => $person['name'], 'city' => $person['city'],
            'member_number' => $this->newMemberNumber(), 'type' => 'anggota_chapter', 'status' => 'aktif',
            'joined_at' => $today->toDateString(),
        ]);
        app(JoinChapter::class)->handle($member, $chapter, $today);
        AuditLog::record($actor, 'member.created_by_setup', $member, $chapter->id);

        return $member;
    }

    /** @param list<array{0: Organization, 1: string, 2: MemberProfile}> $posts Ketua lebih dulu di tiap organisasi. */
    private function appoint(User $actor, array $posts, array $term): void
    {
        $boards = app(BoardService::class);
        foreach ($posts as [$organization, $post, $member]) {
            if ($post === 'head') {
                $boards->appointHead($organization, [
                    'member_number' => $member->member_number, 'mandate_basis' => 'Data awal', 'term' => $term,
                ], $actor);

                continue;
            }
            $type = $organization->type->value;
            $code = 'bendahara_'.($organization->type === OrganizationType::National ? 'pusat' : $type);
            $position = Position::query()->create([
                'organization_id' => $organization->id, 'organization_type' => $type, 'name' => 'Bendahara',
                'level' => 'inti', 'role_id' => Role::query()->where('code', $code)->sole()->id,
            ]);
            AuditLog::record($actor, 'position.created', $position, $organization->id);
            $boards->assign(
                Term::query()->where('organization_id', $organization->id)->where('status', 'aktif')->sole(),
                ['position_id' => $position->id, 'member_number' => $member->member_number, 'mandate_basis' => 'Data awal'],
                $actor,
            );
        }
    }
}
