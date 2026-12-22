<?php

namespace Tests;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /**
     * Pastikan PostgreSQL sendiri yang menolak. Savepoint menjaga transaksi test tetap hidup.
     */
    protected function assertRejectedByDatabase(string $constraint, Closure $write): void
    {
        try {
            DB::transaction($write);
        } catch (QueryException $e) {
            $this->assertStringContainsString($constraint, $e->getMessage());

            return;
        }

        $this->fail("Database menerima data yang seharusnya ditolak oleh {$constraint}.");
    }
}
