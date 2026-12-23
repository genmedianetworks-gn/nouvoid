-- Akun database untuk aplikasi yang BUKAN pemilik tabel: tidak bisa mematikan trigger penjaga,
-- mengubah struktur, atau mengubah/menghapus buku kas dan audit log.
-- Dipakai mulai produksi (Stage 8B). Belum dipakai di PC pengembangan.
--
-- Jalankan sebagai PEMILIK tabel (akun migrasi), di database aplikasi, sesudah `php artisan migrate`:
--   psql -d nouvoid -f scripts/db-runtime-role.sql
--   psql -d nouvoid -c "\password nouvoid_app"
-- Lalu isi DB_USERNAME=nouvoid_app untuk aplikasi; migrasi tetap memakai akun pemilik.

do $$ begin
    if not exists (select from pg_roles where rolname = 'nouvoid_app') then
        create role nouvoid_app login;
    end if;
end $$;

grant usage on schema public to nouvoid_app;
grant select, insert, update, delete on all tables in schema public to nouvoid_app;
grant usage, select, update on all sequences in schema public to nouvoid_app;
-- Tabel dari migrasi berikutnya ikut mendapat hak yang sama.
alter default privileges in schema public grant select, insert, update, delete on tables to nouvoid_app;
alter default privileges in schema public grant usage, select, update on sequences to nouvoid_app;

revoke update, delete, truncate on ledger_entries, audit_logs from nouvoid_app;
