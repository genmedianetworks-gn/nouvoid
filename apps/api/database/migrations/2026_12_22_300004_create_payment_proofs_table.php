<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            // Hash file asli: satu bukti hanya untuk satu invoice.
            $table->char('sha256', 64)->unique();
            $table->string('disk', 32);
            $table->string('path')->unique();
            $table->string('mime', 32);
            $table->unsignedInteger('size');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['id', 'invoice_id']);
        });

        DB::unprepared('create trigger payment_proofs_no_change before update or delete on payment_proofs
            for each row execute function finance_append_only();');
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_proofs');
    }
};
