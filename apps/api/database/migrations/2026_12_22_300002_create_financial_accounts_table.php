<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->string('organization_type', 16);
            $table->string('name', 100);
            $table->string('type', 20);
            $table->bigInteger('opening_balance')->default(0);
            $table->string('bank_name', 100);
            $table->string('account_number', 40);
            $table->string('account_holder', 150);
            $table->string('status', 16)->default('aktif');
            $table->timestampsTz();

            $table->foreign(['organization_id', 'organization_type'], 'financial_accounts_organization_foreign')
                ->references(['id', 'type'])->on('organizations')->restrictOnDelete();
            // Sasaran FK gabungan dari invoices: rekening tujuan harus milik organisasi penerima.
            $table->unique(['id', 'organization_id']);
        });

        DB::statement("alter table financial_accounts add constraint financial_accounts_type_check check (type in ('umum', 'event', 'merchandise', 'internal_chapter'))");
        DB::statement("alter table financial_accounts add constraint financial_accounts_internal_check check (type <> 'internal_chapter' or organization_type = 'chapter')");
        DB::statement("alter table financial_accounts add constraint financial_accounts_status_check check (status in ('aktif', 'nonaktif'))");
        DB::statement('alter table financial_accounts add constraint financial_accounts_balance_check check (opening_balance >= 0)');
        DB::statement("create unique index financial_accounts_one_active_per_type on financial_accounts (organization_id, type) where status = 'aktif'");
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_accounts');
    }
};
