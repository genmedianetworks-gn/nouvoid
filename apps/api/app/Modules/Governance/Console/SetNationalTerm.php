<?php

namespace App\Modules\Governance\Console;

use App\Modules\Governance\Actions\TermService;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Enums\OrganizationType;
use App\Support\DomainError;
use Illuminate\Console\Command;

/** Nasional tidak punya organisasi di atasnya, jadi tanggalnya hanya diubah dari server. */
class SetNationalTerm extends Command
{
    protected $signature = 'governance:set-national-term {term : ID periode} {--starts-on=} {--ends-on=}';

    protected $description = 'Mengubah tanggal periode nasional';

    public function handle(TermService $terms): int
    {
        $term = Term::query()->with('organization')->find($this->argument('term'));
        if ($term?->organization->type !== OrganizationType::National) {
            $this->error('Periode nasional tidak ditemukan.');

            return self::FAILURE;
        }

        $data = array_filter(['starts_on' => $this->option('starts-on'), 'ends_on' => $this->option('ends-on')]);
        foreach ($data as $date) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $this->error('Format tanggal: YYYY-MM-DD.');

                return self::FAILURE;
            }
        }
        if ($data === []) {
            $this->error('Isi --starts-on atau --ends-on.');

            return self::FAILURE;
        }

        try {
            $terms->update($term, $data, null);
        } catch (DomainError $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('Selesai.');

        return self::SUCCESS;
    }
}
