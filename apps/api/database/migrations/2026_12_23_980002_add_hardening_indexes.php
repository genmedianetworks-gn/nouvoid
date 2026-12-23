<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Indeks untuk antrean, jadwal pelepasan, dan pencarian teks (diukur dengan tests/perf). */
return new class extends Migration
{
    private const INDEXES = [
        'invoices_status_due' => 'invoices (status, due_at)',
        'payments_status' => 'payments (status, id)',
        'expenses_status' => 'expenses (status, voting_deadline_at)',
        'events_status_starts' => 'events (status, starts_at)',
        'event_registrations_hold' => "event_registrations (hold_expires_at) where status = 'menunggu_bayar'",
        'listings_title_trgm' => 'listings using gin (title gin_trgm_ops)',
        'listings_description_trgm' => 'listings using gin (description gin_trgm_ops)',
        'listings_location_trgm' => 'listings using gin (location gin_trgm_ops)',
        'partners_name_trgm' => 'partners using gin (business_name gin_trgm_ops)',
        'products_name_trgm' => 'products using gin (name gin_trgm_ops)',
    ];

    public function up(): void
    {
        // Ekstensi tepercaya sejak PostgreSQL 13: pemilik database boleh memasangnya.
        DB::statement('create extension if not exists pg_trgm');
        foreach (self::INDEXES as $name => $definition) {
            DB::statement("create index {$name} on {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index if exists {$name}");
        }
    }
};
