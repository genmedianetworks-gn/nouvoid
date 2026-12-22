"use client";

import { useState, type FormEvent } from "react";
import { api, type Page } from "@/lib/api";
import {
  DUE_LABELS,
  type DueRow,
  type Membership,
  type OrgStatus,
  type Renewal,
} from "@/lib/dues";
import { PURPOSE_LABELS, rupiah, type Invoice } from "@/lib/finance";
import type { Grant } from "@/lib/governance";
import { newKey } from "@/lib/registration";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Shell, useAction } from "../registrasi/shell";

export function Dues() {
  return <Shell title="Iuran">{(token) => <Sections token={token} />}</Shell>;
}

type Props = { token: string; version: number; changed: () => void };

function Sections({ token }: { token: string }) {
  // Naik setiap ada perubahan, agar semua daftar dimuat ulang.
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const grants = useLoad("grants", () => api<{ data: Grant[] }>("/me/permissions", { token }));
  const shared = { token, version, changed };

  return (
    <>
      <MyMembership {...shared} />
      <MyDues {...shared} />
      <Loaded {...grants}>
        {({ data }) => {
          const holders = (code: string) =>
            data.filter((g) => g.permissions.some((p) => p.code === code));
          return (
            <>
              {holders("org.view_status_reason").map((g) => (
                <Status key={`${g.organization.id}-${g.position}`} {...shared} organization={g.organization} />
              ))}
              {holders("members.view")
                .filter((g) => g.organization.type === "chapter")
                .map((g) => (
                  <Renewals key={g.organization.id} {...shared} organization={g.organization} />
                ))}
            </>
          );
        }}
      </Loaded>
      <OrganizationDues {...shared} title="Registrasi ulang chapter" path="/dues/chapter-subscriptions" type="chapter" />
      <OrganizationDues {...shared} title="Iuran bulanan regional" path="/dues/regional" type="regional" />
    </>
  );
}

function MyMembership({ token, version, changed }: Props) {
  const membership = useLoad(`membership-${version}`, () =>
    api<{ data: Membership | null }>("/me/membership", { token }),
  );

  return (
    <Card title="Keanggotaan saya">
      <Loaded {...membership}>
        {({ data }) =>
          data === null ? (
            <p>Akun ini belum menjadi anggota.</p>
          ) : (
            <>
              <p>
                {data.type === "privater" ? "Privater" : "Anggota chapter"} · {data.organization?.name ?? "-"} ·{" "}
                {data.status}
              </p>
              {data.features_locked && <p role="alert">{data.status_reason}</p>}
              {data.paid_until && (
                <p>
                  Terbayar sampai {data.paid_until}
                  {data.reminder_due && " · segera perpanjang"}
                </p>
              )}
              {data.can_renew && <Renew token={token} changed={changed} options={data.options} />}
              {data.renewals.length > 0 && <RenewalList rows={data.renewals} />}
            </>
          )
        }
      </Loaded>
    </Card>
  );
}

function Renew({ token, changed, options }: { token: string; changed: () => void; options: Membership["options"] }) {
  const action = useAction(token, changed);
  const [periods, setPeriods] = useState(options[0]?.periods ?? 1);
  // Kunci baru hanya setelah berhasil, sehingga kirim ulang tidak menggandakan tagihan.
  const [key, setKey] = useState(newKey);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (await action.send("/me/privater-renewals", { periods }, key)) setKey(newKey());
  }

  return (
    <form onSubmit={submit} className={styles.form}>
      <label>
        Perpanjang
        <select
          value={periods}
          onChange={(e) => {
            setPeriods(Number(e.target.value));
            setKey(newKey());
          }}
        >
          {options.map((o) => (
            <option key={o.periods} value={o.periods}>
              {o.periods} {o.unit} · {rupiah(o.amount)}
            </option>
          ))}
        </select>
      </label>
      <button type="submit" disabled={action.busy}>
        {action.busy ? "Memproses…" : "Buat tagihan"}
      </button>
      {action.error && <p role="alert">{action.error}</p>}
    </form>
  );
}

function RenewalList({ rows }: { rows: Renewal[] }) {
  return (
    <ul className={styles.list}>
      {rows.map((r) => (
        <li key={r.id}>
          <strong>{r.member_name ?? `Iuran anggota ${r.year}`}</strong>
          <span className={styles.muted}>
            {r.member_number ? `${r.member_number} · ` : ""}
            {r.year} · {rupiah(r.amount)} · {DUE_LABELS[r.status] ?? r.status} · tenggat {r.due_at.slice(0, 10)}
          </span>
        </li>
      ))}
    </ul>
  );
}

function MyDues({ token, version }: Props) {
  const dues = useLoad(`my-dues-${version}`, () => api<Page<Invoice & { reminder_due: boolean }>>("/me/dues", { token }));

  return (
    <Card title="Tagihan iuran saya">
      <Loaded {...dues}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Belum ada tagihan iuran.</p>
          ) : (
            <ul className={styles.list}>
              {data.map((bill) => (
                <li key={bill.id}>
                  <strong>
                    {bill.number} · {rupiah(bill.amount)}
                  </strong>
                  <span className={styles.muted}>
                    {PURPOSE_LABELS[bill.purpose] ?? bill.purpose} · {bill.payer_name} · {bill.status} · tenggat{" "}
                    {bill.due_at.slice(0, 10)}
                    {bill.has_pending_payment && " · menunggu verifikasi"}
                    {bill.reminder_due && " · segera dibayar"}
                  </span>
                </li>
              ))}
            </ul>
          )
        }
      </Loaded>
      <p>
        <a href="/pembayaran">Unggah atau verifikasi bukti bayar</a>
      </p>
    </Card>
  );
}

function Status({ token, version, organization }: Props & { organization: Grant["organization"] }) {
  const status = useLoad(`status-${organization.id}-${version}`, () =>
    api<{ data: OrgStatus }>(`/organizations/${organization.id}/status`, { token }),
  );

  return (
    <Card title={`Status ${organization.name}`}>
      <Loaded {...status}>
        {({ data }) => (
          <>
            <p>Status: {data.status}</p>
            {data.status_reason && <p role="alert">{data.status_reason}</p>}
            {data.has_voting_right !== null && <p>Hak memilih: {data.has_voting_right ? "ada" : "tidak ada"}</p>}
          </>
        )}
      </Loaded>
    </Card>
  );
}

function Renewals({ token, version, organization }: Props & { organization: Grant["organization"] }) {
  const renewals = useLoad(`renewals-${organization.id}-${version}`, () =>
    api<Page<Renewal>>(`/organizations/${organization.id}/membership-renewals`, { token }),
  );

  return (
    <Card title={`Iuran anggota ${organization.name}`}>
      <Loaded {...renewals}>
        {({ data }) => (data.length === 0 ? <p>Belum ada iuran anggota.</p> : <RenewalList rows={data} />)}
      </Loaded>
    </Card>
  );
}

function OrganizationDues({
  token,
  version,
  changed,
  title,
  path,
  type,
}: Props & { title: string; path: string; type: "chapter" | "regional" }) {
  const dues = useLoad(`${type}-${version}`, () =>
    api<Page<DueRow> & { meta: { can_generate: boolean } }>(path, { token }),
  );
  const action = useAction(token, changed);

  return (
    <Card title={title}>
      <Loaded {...dues}>
        {({ data, meta }) => (
          <>
            {meta.can_generate && (
              <button type="button" disabled={action.busy} onClick={() => action.send("/dues/generate", { type })}>
                Buat tagihan periode berjalan
              </button>
            )}
            {data.length === 0 ? (
              <p>Tidak ada data yang boleh Anda lihat.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((due) => (
                  <Row key={due.id} token={token} changed={changed} due={due} path={path} />
                ))}
              </ul>
            )}
          </>
        )}
      </Loaded>
      {action.error && <p role="alert">{action.error}</p>}
    </Card>
  );
}

function Row({ token, changed, due, path }: { token: string; changed: () => void; due: DueRow; path: string }) {
  const action = useAction(token, changed);
  const [reason, setReason] = useState("");

  return (
    <li>
      <strong>
        {due.organization.name} · {due.period}
      </strong>
      <span className={styles.muted}>
        {rupiah(due.amount)} · {DUE_LABELS[due.status] ?? due.status} · tenggat {due.due_at.slice(0, 10)}
        {due.proof_pending && " · bukti menunggu verifikasi"}
        {due.reminder_due && " · segera jatuh tempo"}
        {due.waiver_reason && ` · ${due.waiver_reason}`}
      </span>
      {due.can_waive && (
        <form
          className={styles.form}
          onSubmit={(e) => {
            e.preventDefault();
            action.send(`${path}/${due.id}/waive`, { reason });
          }}
        >
          <input aria-label="Alasan pembebasan" value={reason} onChange={(e) => setReason(e.target.value)} required />
          <button type="submit" className={styles.secondary} disabled={action.busy}>
            Bebaskan
          </button>
          {action.error && <p role="alert">{action.error}</p>}
        </form>
      )}
    </li>
  );
}
