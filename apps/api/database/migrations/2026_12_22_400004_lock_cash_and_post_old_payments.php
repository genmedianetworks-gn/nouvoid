<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RULES = [
        'expense.extra_approval_threshold' => 1_000_000,
        'expense.voting_hours' => 24,
        'expense.min_approvals' => 3,
    ];

    public function up(): void
    {
        foreach (self::RULES as $key => $value) {
            DB::table('rule_settings')->insertOrIgnore(['key' => $key, 'value' => json_encode($value), 'effective_from' => '2026-01-01']);
        }

        DB::unprepared(<<<'SQL'
            create or replace function financial_accounts_guard() returns trigger language plpgsql as $$
            begin
                if new.opening_balance is distinct from old.opening_balance then
                    raise exception 'saldo awal kas tidak bisa diubah';
                end if;
                return new;
            end $$;
            create trigger financial_accounts_no_tamper before update on financial_accounts
                for each row execute function financial_accounts_guard();
            create trigger audit_logs_no_truncate before truncate on audit_logs
                for each statement execute function audit_logs_append_only();
            SQL);

        $this->postVerifiedPayments();
    }

    /** Payment yang terverifikasi sebelum ada buku kas. Aman diulang. */
    public function postVerifiedPayments(): void
    {
        DB::statement(<<<'SQL'
            with posted as (
                insert into ledger_entries (organization_id, financial_account_id, entry_date, direction, amount, kind,
                    category, description, payment_id, restricted, created_by)
                select i.organization_id, i.financial_account_id, p.transferred_on, 'masuk', p.amount, 'pembayaran',
                    i.purpose, 'Pembayaran ' || i.number, p.id,
                    i.purpose in ('registrasi_chapter', 'iuran_tahunan_chapter'), p.verified_by
                from payments p join invoices i on i.id = p.invoice_id
                where p.status = 'terverifikasi'
                    and not exists (select 1 from ledger_entries l where l.payment_id = p.id)
                order by p.verified_at, p.id
                returning *
            )
            insert into audit_logs (action, subject_type, subject_id, organization_id, after)
            select 'ledger.posted', 'ledger_entries', id, organization_id, to_jsonb(posted) from posted
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists audit_logs_no_truncate on audit_logs;
            drop trigger if exists financial_accounts_no_tamper on financial_accounts;
            drop function if exists financial_accounts_guard()');
        // rule_settings hanya bertambah; nilai awalnya ikut hilang bersama tabelnya.
    }
};
