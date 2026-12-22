<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rule_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80);
            $table->jsonb('value');
            $table->date('effective_from');
            $table->foreignId('changed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['key', 'effective_from']);
        });

        Schema::create('fee_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('purpose', 30);
            $table->bigInteger('amount');
            $table->string('period_unit', 8);
            $table->unsignedInteger('due_days')->nullable();
            $table->boolean('expires_unpaid')->default(false);
            $table->boolean('allows_partial')->default(false);
            $table->date('effective_from');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['organization_id', 'purpose', 'effective_from']);
        });

        DB::statement("alter table fee_schedules add constraint fee_schedules_purpose_check check (purpose in (
            'registrasi_member', 'registrasi_chapter', 'perpanjangan', 'iuran_tahunan_chapter',
            'iuran_bulanan_regional', 'langganan_mitra', 'pesanan'))");
        DB::statement('alter table fee_schedules add constraint fee_schedules_amount_check check (amount > 0)');
        DB::statement("alter table fee_schedules add constraint fee_schedules_period_unit_check check (period_unit in ('sekali', 'bulan', 'tahun'))");

        // Aturan lama tidak diubah: perubahan adalah baris baru dengan tanggal berlaku.
        DB::unprepared(<<<'SQL'
            create or replace function finance_append_only() returns trigger language plpgsql as $$
            begin
                raise exception '% hanya bertambah', tg_table_name;
            end $$;
            create trigger rule_settings_no_change before update or delete on rule_settings
                for each row execute function finance_append_only();
            create trigger fee_schedules_no_change before update or delete on fee_schedules
                for each row execute function finance_append_only();
            SQL);

        // Nilai awal. Pusat menggantinya dengan baris baru, bukan dengan mengubah kode.
        foreach ([
            'invoice.default_due_days' => 14,
            'payment_proof.max_kb' => 5120,
            'payment_proof.url_ttl_minutes' => 5,
        ] as $key => $value) {
            DB::table('rule_settings')->insert(['key' => $key, 'value' => json_encode($value), 'effective_from' => '2026-01-01']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_schedules');
        Schema::dropIfExists('rule_settings');
        DB::unprepared('drop function if exists finance_append_only()');
    }
};
