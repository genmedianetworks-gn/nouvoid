<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Sidik foto nota, supaya kiriman ulang tidak membuat bukti ganda. Baris lama dibiarkan kosong. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_receipts', fn (Blueprint $table) => $table->char('sha256', 64)->nullable());
        DB::statement('create unique index cash_receipts_expense_hash on cash_receipts (expense_id, sha256) where sha256 is not null and expense_id is not null');
        DB::statement('create unique index cash_receipts_income_hash on cash_receipts (cash_income_id, sha256) where sha256 is not null and cash_income_id is not null');
    }

    public function down(): void
    {
        Schema::table('cash_receipts', fn (Blueprint $table) => $table->dropColumn('sha256'));
    }
};
