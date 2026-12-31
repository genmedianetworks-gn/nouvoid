"use client";

import Link from "next/link";
import { useEffect, useState, type FormEvent, type ReactNode } from "react";
import { api, ApiError } from "@/lib/api";
import { STATUS_LABELS, type FinanceOrganization, type VoteRequest } from "@/lib/cashbook";
import { rupiah } from "@/lib/finance";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { setToken, useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import screen from "../screens.module.css";
import { Avatar } from "../avatar";

export function Screen({ title, children }: { title: string; children: (token: string) => ReactNode }) {
  const token = useToken();

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>{title}</h1>
      <p className={styles.subnav}>
        <Link href="/buku-kas">Buku kas</Link>  <Link href="/pengeluaran">Pengajuan</Link> 
        <Link href="/persetujuan">Persetujuan</Link>
      </p>
      {token ? (
        <div key={token} className={styles.form}>
          {children(token)}
        </div>
      ) : (
        <Card title="Status login">
          <p>Masuk sebagai pengurus untuk melanjutkan.</p>
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

/** Pilihan organisasi dari penugasan user, menurut server. */
export function Organizations({
  token,
  only,
  children,
}: {
  token: string;
  only: (row: FinanceOrganization) => boolean;
  children: (row: FinanceOrganization) => ReactNode;
}) {
  const mine = useLoad("finance", () => api<{ data: FinanceOrganization[] }>("/me/finance", { token }));
  const [selected, setSelected] = useState<number | null>(null);
  const expired = mine.state.kind === "error" && mine.state.error.code === "unauthenticated";

  useEffect(() => {
    if (expired) setToken(null);
  }, [expired]);

  return (
    <Loaded {...mine}>
      {({ data }) => {
        const rows = data.filter(only);
        const current = rows.find((row) => row.organization.id === selected) ?? rows[0];
        if (!current) return <p>Akun ini tidak punya akses di halaman ini.</p>;

        return (
          <>
            <label>
              Organisasi{" "}
              <select
                value={current.organization.id}
                onChange={(event) => setSelected(Number(event.target.value))}
              >
                {rows.map((row) => (
                  <option key={row.organization.id} value={row.organization.id}>
                    {row.organization.name}
                  </option>
                ))}
              </select>
            </label>
            <div key={current.organization.id} className={styles.form}>
              {children(current)}
            </div>
          </>
        );
      }}
    </Loaded>
  );
}

/** Jalankan satu aksi; pesan gagal dari server ditampilkan apa adanya. */
export function useAction(done: () => void) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function run(action: () => Promise<unknown>) {
    setBusy(true);
    setError(null);
    try {
      await action();
      done();
    } catch (e) {
      setError((e as ApiError).message);
    }
    setBusy(false);
  }

  return { busy, error, run };
}

/** Isian satu baris plus tombol; dipakai untuk alasan. */
export function ReasonForm({
  label,
  button,
  required = true,
  busy,
  onSubmit,
}: {
  label: string;
  button: string;
  required?: boolean;
  busy: boolean;
  onSubmit: (reason: string) => void;
}) {
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    onSubmit(String(new FormData(event.currentTarget).get("reason") ?? ""));
  }

  return (
    <form onSubmit={submit} className={styles.form}>
      <label>
        {label}
        <input name="reason" maxLength={500} required={required} />
      </label>
      <button type="submit" disabled={busy} className={styles.secondary}>
        {button}
      </button>
    </form>
  );
}

/** Status, hitungan suara, dan tombol yang diizinkan server untuk satu pengajuan. */
export function Voting({
  token,
  path,
  request,
  changed,
}: {
  token: string;
  path: string;
  request: VoteRequest;
  changed: () => void;
}) {
  const { busy, error, run } = useAction(changed);
  const send = (suffix: string, body?: unknown) =>
    run(() => api(`${path}/${suffix}`, { method: "POST", token, body }));
  const { tally } = request;

  return (
    <>
      <p>
        {rupiah(request.amount)} · <strong>{STATUS_LABELS[request.status] ?? request.status}</strong>
      </p>
      <p className={styles.muted}>
        Diajukan {request.submitter_name} · {request.organization.name}
      </p>
      {tally && (
        <>
          <div className={screen.bar} aria-hidden="true">
            <i className={screen.yes} style={{ flexGrow: tally.approve + tally.auto }} />
            <i className={screen.no} style={{ flexGrow: tally.reject }} />
            <i style={{ flexGrow: tally.waiting }} />
          </div>
          <p className={styles.muted}>
            Setuju {tally.approve} (minimal {tally.minimum}){tally.auto > 0 && ` + ${tally.auto} otomatis`}, tolak {tally.reject}, belum {tally.waiting}.{" "}
            {request.requires_unanimous
              ? "Butuh semua suara, tanpa setuju otomatis."
              : `Tenggat ${request.voting_deadline_at?.slice(0, 16).replace("T", " ")} WIB.`}
          </p>
        </>
      )}
      {request.awaiting_extra && <p role="status">Lewat tenggat, masih menunggu suara yang belum masuk.</p>}
      {request.rejection_reason && <p>Alasan: {request.rejection_reason}</p>}
      {request.approvals.length > 0 && (
        <ul className={screen.rows}>
          {request.approvals.map((approval) => (
            <li key={approval.id} className={screen.row}>
              <Avatar name={approval.name} />
              <div>
                <strong>{approval.name}</strong>
                {approval.reason && <small>{approval.reason}</small>}
                {approval.can_excuse && (
                  <ReasonForm
                    label={`Alasan ${approval.name} berhalangan`}
                    button="Tandai berhalangan"
                    busy={busy}
                    onSubmit={(reason) => send(`approvals/${approval.id}/excuse`, { reason })}
                  />
                )}
              </div>
              <span>
                {approval.decision
                  ? `${approval.decision}${approval.source === "otomatis" ? " (otomatis)" : ""}`
                  : approval.excused_reason
                    ? `berhalangan (${approval.excused_reason})`
                    : approval.lapsed
                      ? "gugur, jabatan berakhir"
                      : "belum memilih"}
              </span>
            </li>
          ))}
        </ul>
      )}
      {request.can_vote && (
        <>
          <button type="button" disabled={busy} onClick={() => send("votes", { decision: "setuju" })}>
            Setuju
          </button>
          <ReasonForm
            label="Alasan menolak"
            button="Tolak"
            busy={busy}
            onSubmit={(reason) => send("votes", { decision: "tolak", reason })}
          />
        </>
      )}
      {request.can_cancel && (
        <button type="button" disabled={busy} className={styles.secondary} onClick={() => send("cancel")}>
          Batalkan pengajuan
        </button>
      )}
      {error && <p role="alert">{error}</p>}
    </>
  );
}
