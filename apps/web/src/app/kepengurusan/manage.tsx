"use client";

import { api, type Organization } from "@/lib/api";
import type { Board, ManagedTerm, Position, Role, Unit } from "@/lib/governance";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Action, SubmitForm } from "./actions";

/** Periode, jabatan, unit, dan penugasan. Yang tidak berwenang cukup melihat pesan penolakan server. */
export function Manage({ token, organization }: { token: string; organization: Organization }) {
  const base = `/organizations/${organization.id}`;
  const load = useLoad(`manage-${organization.id}`, async () => {
    const [terms, positions, units, board, roles] = await Promise.all([
      api<{ data: ManagedTerm[] }>(`${base}/terms`, { token }),
      api<{ data: Position[] }>(`${base}/positions`, { token }).catch(() => ({ data: [] })),
      api<{ data: Unit[] }>(`${base}/units`, { token }).catch(() => ({ data: [] })),
      api<{ data: Board }>(`${base}/board`, { token }),
      api<{ data: Role[] }>(`/roles?organization_type=${organization.type}`, { token }).catch(() => ({ data: [] })),
    ]);

    return { terms: terms.data, positions: positions.data, units: units.data, board: board.data, roles: roles.data };
  });
  const done = load.retry;

  return (
    <Card title="Kelola kepengurusan">
      <Loaded {...load}>
        {({ terms, positions, units, board, roles }) => {
          const open = terms.find((t) => t.status === "aktif") ?? terms.find((t) => t.status === "draf");

          return (
            <>
              <h3>Periode</h3>
              <ul className={styles.list}>
                {terms.map((t) => (
                  <li key={t.id}>
                    <strong>{t.name}</strong>
                    <span className={styles.muted}>
                      {t.starts_on} sampai {t.ends_on} · {t.status}
                    </span>
                    {t.status === "draf" && (
                      <>
                        <Action label="Aktifkan" token={token} path={`/terms/${t.id}/activate`} done={done} />
                        <Action label="Hapus" token={token} path={`/terms/${t.id}`} method="DELETE" done={done} />
                      </>
                    )}
                    {t.status === "aktif" && <Action label="Tutup periode" token={token} path={`/terms/${t.id}/close`} done={done} />}
                  </li>
                ))}
              </ul>
              <SubmitForm title="Periode baru" token={token} path={`${base}/terms`} submit="Simpan draf" done={done}>
                <label>Nama<input name="name" required /></label>
                <label>Mulai<input name="starts_on" type="date" required /></label>
                <label>Selesai<input name="ends_on" type="date" required /></label>
              </SubmitForm>

              <h3>Unit atau divisi</h3>
              <ul className={styles.list}>
                {units.map((u) => (
                  <li key={u.id}>
                    <strong>{u.name}</strong>
                    <span className={styles.muted}>
                      {u.function} · {u.status}
                    </span>
                    <Action label="Hapus" token={token} path={`/units/${u.id}`} method="DELETE" done={done} />
                  </li>
                ))}
              </ul>
              <SubmitForm title="Unit baru" token={token} path={`${base}/units`} submit="Simpan" done={done}>
                <label>Nama<input name="name" required /></label>
                <label>
                  Fungsi
                  <select name="function" defaultValue="lainnya">
                    {["mitra", "keuangan", "acara", "lainnya", "pengawas"].map((f) => (
                      <option key={f}>{f}</option>
                    ))}
                  </select>
                </label>
              </SubmitForm>

              <h3>Jabatan</h3>
              <ul className={styles.list}>
                {positions.map((p) => (
                  <li key={p.id}>
                    <strong>{p.name}</strong>
                    <span className={styles.muted}>
                      {p.level} · {p.status}
                    </span>
                    <Action label="Hapus" token={token} path={`/positions/${p.id}`} method="DELETE" done={done} />
                  </li>
                ))}
              </ul>
              <SubmitForm title="Jabatan baru" token={token} path={`${base}/positions`} submit="Simpan" done={done}>
                <label>Nama<input name="name" required /></label>
                <label>
                  Tingkat
                  <select name="level" defaultValue="inti">
                    <option value="inti">Inti</option>
                    <option value="divisi">Divisi</option>
                  </select>
                </label>
                <label>
                  Unit (untuk divisi)
                  <select name="org_unit_id" defaultValue="">
                    <option value="">Tanpa unit</option>
                    {units.map((u) => (
                      <option key={u.id} value={u.id}>{u.name}</option>
                    ))}
                  </select>
                </label>
                <label>
                  Peran (izin)
                  <select name="role_id" defaultValue="">
                    <option value="">Tanpa izin</option>
                    {roles.filter((r) => !r.is_head).map((r) => (
                      <option key={r.id} value={r.id}>{r.name}</option>
                    ))}
                  </select>
                </label>
              </SubmitForm>

              <h3>Penugasan</h3>
              <ul className={styles.list}>
                {board.assignments.map((a) => (
                  <li key={a.id}>
                    <strong>{a.member_name}</strong>
                    <span className={styles.muted}>{a.position}</span>
                    <Action label="Akhiri" token={token} path={`/assignments/${a.id}/end`} ask={{ name: "reason", label: "Alasan diakhiri" }} done={done} />
                    <SubmitForm title="Ganti antar waktu" token={token} path={`/assignments/${a.id}/replace`} submit="Ganti" done={done}>
                      <label>Nomor anggota pengganti<input name="member_number" required /></label>
                      <label>Alasan<input name="reason" required /></label>
                    </SubmitForm>
                  </li>
                ))}
              </ul>
              {open && (
                <SubmitForm title="Catat penugasan" token={token} path={`/terms/${open.id}/assignments`} submit="Catat" done={done}>
                  <label>
                    Jabatan
                    <select name="position_id" required>
                      {positions.map((p) => (
                        <option key={p.id} value={p.id}>{p.name}</option>
                      ))}
                    </select>
                  </label>
                  <label>Nomor anggota<input name="member_number" required /></label>
                  <label>Dasar mandat<input name="mandate_basis" /></label>
                </SubmitForm>
              )}
            </>
          );
        }}
      </Loaded>
    </Card>
  );
}
