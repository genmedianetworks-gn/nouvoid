<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const USER_PAYERS = "'registrasi_member', 'registrasi_chapter', 'langganan_mitra', 'layanan_mitra', 'pesanan'";

    private const PURPOSES = "'registrasi_member', 'registrasi_chapter', 'perpanjangan', 'iuran_tahunan_chapter', 'iuran_bulanan_regional', 'langganan_mitra', 'layanan_mitra', 'pesanan'";

    public function up(): void
    {
        $this->replaceCheck('invoices', 'invoices_purpose_check', 'purpose in ('.self::PURPOSES.", 'sponsorship', 'tiket_event')");
        $this->replaceCheck('invoices', 'invoices_user_payer_check', 'payer_user_id is null or purpose in ('.self::USER_PAYERS.", 'sponsorship', 'tiket_event')");
        // Sponsor tanpa akun: tagihannya tidak punya akun pembayar.
        $this->replaceCheck('invoices', 'invoices_one_payer_check', "num_nonnulls(payer_member_profile_id, payer_organization_id, payer_user_id) = 1
            or (purpose = 'sponsorship' and num_nonnulls(payer_member_profile_id, payer_organization_id, payer_user_id) = 0)");
        // Sponsorship yang dibatalkan boleh sudah terbayar sebagian; uangnya diurus lewat pengembalian.
        $this->replaceCheck('invoices', 'invoices_status_check', $this->statusCheck("(status = 'batal' and purpose = 'sponsorship') or "));

        Schema::create('event_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('organization_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('registration_id')->nullable()->index()->constrained('event_registrations')->restrictOnDelete();
            $table->foreignId('sponsorship_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->bigInteger('amount');
            $table->string('cause', 20);
            $table->string('status', 20)->default('menunggu');
            $table->string('bank_reference', 64)->nullable();
            $table->date('refunded_on')->nullable();
            $table->foreignId('refunded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement("alter table event_refunds add constraint event_refunds_check check (num_nonnulls(registration_id, sponsorship_id) = 1
            and cause in ('event_batal', 'sponsorship_batal', 'terlambat') and status in ('menunggu', 'dikembalikan', 'tidak_dikembalikan')
            and (amount > 0 or status = 'tidak_dikembalikan') and amount >= 0
            and (status = 'dikembalikan') = (bank_reference is not null and refunded_on is not null)
            and (status = 'menunggu') = (refunded_by is null)
            and (status <> 'tidak_dikembalikan' or note is not null))");

        Schema::create('event_surplus_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('transfer_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('report_id')->constrained('org_reports')->restrictOnDelete();
            $table->bigInteger('amount');
            $table->bigInteger('held_amount');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('sponsorship_public_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsorship_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignId('sponsorship_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('registration_id')->nullable()->constrained('event_registrations')->restrictOnDelete();
            $table->foreignId('event_refund_id')->nullable()->unique()->constrained('event_refunds')->restrictOnDelete();
        });
        DB::statement("alter table ledger_entries add constraint ledger_entries_event_money_check check (
            (event_refund_id is null or kind = 'pembalik') and (num_nonnulls(sponsorship_id, registration_id) = 0 or kind = 'pembayaran'))");
        $this->ledgerGuard();

        DB::unprepared(<<<'SQL'
            create trigger event_surplus_transfers_no_change before update or delete on event_surplus_transfers
                for each row execute function ledger_entries_append_only();

            create or replace function event_surplus_needs_report() returns trigger language plpgsql as $$
            begin
                if not exists (select 1 from org_reports where id = new.report_id and event_id = new.event_id and status = 'terbit') then
                    raise exception 'sisa dana dipindah hanya setelah laporan terbit';
                end if;
                return new;
            end $$;
            create trigger event_surplus_rules before insert on event_surplus_transfers
                for each row execute function event_surplus_needs_report();

            create or replace function event_refunds_guard() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'pengembalian tidak boleh dihapus';
                end if;
                if old.status <> 'menunggu' or row(new.event_id, new.payment_id, new.registration_id, new.sponsorship_id, new.cause)
                    is distinct from row(old.event_id, old.payment_id, old.registration_id, old.sponsorship_id, old.cause)
                    or new.amount > old.amount then
                    raise exception 'pengembalian tidak bisa diubah';
                end if;
                return new;
            end $$;
            create trigger event_refunds_no_tamper before update or delete on event_refunds
                for each row execute function event_refunds_guard();

            -- Kas event hanya boleh mengeluarkan transfer yang tercatat sebagai pemindahan sisa dana.
            create or replace function ledger_entries_check_event_cash() returns trigger language plpgsql as $$
            declare owner bigint;
            begin
                select event_id into owner from financial_accounts where id = new.financial_account_id;
                if new.kind = 'transfer' and new.direction = 'keluar' and owner is not null
                    and not exists (select 1 from event_surplus_transfers where transfer_id = new.transfer_id and event_id = owner) then
                    raise exception 'dana kas event tidak bisa dipindahkan';
                end if;
                if new.sponsorship_id is not null and owner is distinct from (select event_id from sponsorships where id = new.sponsorship_id) then
                    raise exception 'dana sponsor harus masuk kas event';
                end if;
                if new.registration_id is not null and owner is distinct from (select event_id from event_registrations where id = new.registration_id) then
                    raise exception 'dana tiket harus masuk kas event';
                end if;
                return new;
            end $$;
            SQL);
    }

    /** Ditolak database bila sudah ada transaksi sponsor atau tiket; data uang tidak dibuang diam-diam. */
    public function down(): void
    {
        $this->replaceCheck('invoices', 'invoices_purpose_check', 'purpose in ('.self::PURPOSES.')');
        $this->replaceCheck('invoices', 'invoices_user_payer_check', 'payer_user_id is null or purpose in ('.self::USER_PAYERS.')');
        $this->replaceCheck('invoices', 'invoices_one_payer_check', 'num_nonnulls(payer_member_profile_id, payer_organization_id, payer_user_id) = 1');
        $this->replaceCheck('invoices', 'invoices_status_check', $this->statusCheck(''));
        DB::unprepared(<<<'SQL'
            create or replace function ledger_entries_check_event_cash() returns trigger language plpgsql as $$
            begin
                if new.kind = 'transfer' and new.direction = 'keluar'
                    and exists (select 1 from financial_accounts where id = new.financial_account_id and event_id is not null) then
                    raise exception 'dana kas event tidak bisa dipindahkan';
                end if;
                return new;
            end $$;
            SQL);
        DB::statement('alter table ledger_entries drop constraint ledger_entries_event_money_check');
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sponsorship_id');
            $table->dropConstrainedForeignId('registration_id');
            $table->dropConstrainedForeignId('event_refund_id');
        });
        // Fungsi ledger lama tidak membaca kolom yang baru dibuang bila cabang event dihapus.
        $this->ledgerGuard(false);
        foreach (['sponsorship_public_proofs', 'event_surplus_transfers', 'event_refunds'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('drop function if exists event_refunds_guard(); drop function if exists event_surplus_needs_report()');
    }

    private function statusCheck(string $extra): string
    {
        return "(status = 'terbit' and paid_amount = 0)
            or (status = 'sebagian' and paid_amount > 0 and paid_amount < amount)
            or (status = 'lunas' and paid_amount = amount)
            or {$extra}(status in ('batal', 'kedaluwarsa') and paid_amount = 0)";
    }

    private function replaceCheck(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} drop constraint {$name}");
        DB::statement("alter table {$table} add constraint {$name} check ({$expression})");
    }

    private function ledgerGuard(bool $withEvent = true): void
    {
        $event = $withEvent ? <<<'SQL'
            if origin.kind = 'pembayaran' and new.guarantee_claim_id is not null then
                select c.refund_amount into claim_amount
                    from partner_guarantee_claims c
                    join partner_subscriptions s on s.partner_id = c.partner_id
                    join invoices i on i.id = s.invoice_id
                    join payments p on p.invoice_id = i.id
                    where c.id = new.guarantee_claim_id and c.status = 'disetujui' and p.id = origin.payment_id;
                if claim_amount is null then
                    raise exception 'entri pembayaran tidak bisa dibalik';
                end if;
                select coalesce(sum(amount), 0) into used from ledger_entries where guarantee_claim_id = new.guarantee_claim_id;
                if used + new.amount > claim_amount then
                    raise exception 'pembalik melebihi klaim garansi';
                end if;
            elsif origin.kind = 'pembayaran' and new.order_refund_id is not null then
                if not exists (select 1 from order_refunds r where r.id = new.order_refund_id
                    and r.payment_id = origin.payment_id and r.amount = new.amount) then
                    raise exception 'entri pembayaran tidak bisa dibalik';
                end if;
            elsif origin.kind = 'pembayaran' and new.event_refund_id is not null then
                if not exists (select 1 from event_refunds r where r.id = new.event_refund_id
                    and r.payment_id = origin.payment_id and r.amount = new.amount) then
                    raise exception 'entri pembayaran tidak bisa dibalik';
                end if;
            elsif origin.kind in ('pembayaran', 'pembalik') then
                raise exception 'entri % tidak bisa dibalik', origin.kind;
            end if;
            SQL : <<<'SQL'
            if origin.kind = 'pembayaran' and new.guarantee_claim_id is not null then
                select c.refund_amount into claim_amount
                    from partner_guarantee_claims c
                    join partner_subscriptions s on s.partner_id = c.partner_id
                    join invoices i on i.id = s.invoice_id
                    join payments p on p.invoice_id = i.id
                    where c.id = new.guarantee_claim_id and c.status = 'disetujui' and p.id = origin.payment_id;
                if claim_amount is null then
                    raise exception 'entri pembayaran tidak bisa dibalik';
                end if;
                select coalesce(sum(amount), 0) into used from ledger_entries where guarantee_claim_id = new.guarantee_claim_id;
                if used + new.amount > claim_amount then
                    raise exception 'pembalik melebihi klaim garansi';
                end if;
            elsif origin.kind = 'pembayaran' and new.order_refund_id is not null then
                if not exists (select 1 from order_refunds r where r.id = new.order_refund_id
                    and r.payment_id = origin.payment_id and r.amount = new.amount) then
                    raise exception 'entri pembayaran tidak bisa dibalik';
                end if;
            elsif origin.kind in ('pembayaran', 'pembalik') then
                raise exception 'entri % tidak bisa dibalik', origin.kind;
            end if;
            SQL;

        DB::unprepared(<<<SQL
            create or replace function ledger_entries_check_insert() returns trigger language plpgsql as \$\$
            declare origin ledger_entries%rowtype; available bigint; claim_amount bigint; used bigint;
            begin
                if new.kind = 'pembalik' then
                    select * into origin from ledger_entries where id = new.reverses_entry_id;
                    if origin.financial_account_id <> new.financial_account_id or origin.direction = new.direction then
                        raise exception 'pembalik harus di kas yang sama dan berlawanan arah';
                    end if;
                    {$event}
                    if new.amount > origin.amount then
                        raise exception 'pembalik melebihi jumlah asal';
                    end if;
                end if;
                if new.direction = 'keluar' then
                    select opening_balance into available from financial_accounts where id = new.financial_account_id for update;
                    select available + coalesce(sum(case when direction = 'masuk' then amount else -amount end), 0)
                        into available from ledger_entries where financial_account_id = new.financial_account_id;
                    if new.amount > available then
                        raise exception 'saldo kas tidak cukup';
                    end if;
                end if;
                return new;
            end \$\$;
            SQL);
    }
};
