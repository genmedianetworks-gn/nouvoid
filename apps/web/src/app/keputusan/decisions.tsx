"use client";

import Link from "next/link";
import { api } from "@/lib/api";
import { APPEAL_STATUS, DECISION_TYPES, type Appeal, type Decision, type Grant } from "@/lib/governance";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Action, OpenFile, SubmitForm } from "../kepengurusan/actions";

export function Decisions() {
  const token = useToken();

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Keputusan dan banding</h1>
      <p className={styles.subnav}>
        <Link href="/kepengurusan">Kepengurusan</Link>  <Link href="/dokumen">Dokumen organisasi</Link>
      </p>
      {token ? (
        <SignedIn key={token} token={token} />
      ) : (
        <Card title="Status login">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

function SignedIn({ token }: { token: string }) {
  const lists = useLoad("decisions", async () => {
    const [decisions, mine, queue, grants] = await Promise.all([
      api<{ data: Decision[] }>("/decisions", { token }),
      api<{ data: Appeal[] }>("/me/appeals", { token }),
      api<{ data: Appeal[] }>("/appeals", { token }),
      api<{ data: Grant[] }>("/me/permissions", { token }),
    ]);

    return { decisions: decisions.data, mine: mine.data, queue: queue.data, grants: grants.data };
  });
  const done = lists.retry;

  return (
    <Loaded {...lists}>
      {({ decisions, mine, queue, grants }) => {
        const issuers = grants.filter((g) => g.permissions.some((p) => p.code === "decisions.record"));

        return (
          <>
            <Card title="Keputusan">
              {decisions.length === 0 && <p>Tidak ada keputusan yang bisa Anda lihat.</p>}
              <ul className={styles.list}>
                {decisions.map((d) => (
                  <li key={d.id}>
                    <strong>
                      {DECISION_TYPES[d.type]} · {d.subject_label}
                    </strong>
                    <span className={styles.muted}>
                      {d.organization.name} · {d.decided_at.slice(0, 10)} · batas banding {d.appeal_deadline_at.slice(0, 10)}
                    </span>
                    <span className={styles.muted}>Dasar: {d.basis}</span>
                    {d.appeal && <span className={styles.muted}>Banding: {APPEAL_STATUS[d.appeal.status]}</span>}
                    {d.has_evidence && <OpenFile label="Lihat bukti" token={token} path={`/decisions/${d.id}/evidence-url`} />}
                    {d.can_appeal && <Action label="Ajukan banding" token={token} path={`/decisions/${d.id}/appeals`} ask={{ name: "reason", label: "Alasan banding" }} done={done} />}
                  </li>
                ))}
              </ul>
              {issuers.map((g) => (
                <SubmitForm key={g.organization.id} title={`Catat keputusan ${g.organization.name}`} token={token} path={`/organizations/${g.organization.id}/decisions`} submit="Catat" done={done}>
                  <label>
                    Jenis
                    <select name="type" defaultValue="lainnya">
                      {["penangguhan", "hasil_pemilihan", "lainnya"].map((t) => (
                        <option key={t} value={t}>{DECISION_TYPES[t]}</option>
                      ))}
                    </select>
                  </label>
                  <label>Perihal<input name="subject_label" required /></label>
                  <label>Nomor anggota (bila tentang anggota)<input name="member_number" /></label>
                  <label>ID organisasi (bila tentang organisasi)<input name="subject_organization_id" type="number" /></label>
                  <label>Dasar<input name="basis" required /></label>
                  <label>Bukti<input name="evidence" type="file" accept="application/pdf,image/*" /></label>
                </SubmitForm>
              ))}
            </Card>
            <Appeals title="Banding saya" token={token} appeals={mine} done={done} />
            <Appeals title="Menunggu keputusan saya" token={token} appeals={queue} done={done} />
          </>
        );
      }}
    </Loaded>
  );
}

function Appeals({ title, token, appeals, done }: { title: string; token: string; appeals: Appeal[]; done: () => void }) {
  return (
    <Card title={title}>
      {appeals.length === 0 && <p>Tidak ada.</p>}
      <ul className={styles.list}>
        {appeals.map((a) => (
          <li key={a.id}>
            <strong>{a.decision.subject_label}</strong>
            <span className={styles.muted}>{APPEAL_STATUS[a.status]}</span>
            <span className={styles.muted}>Alasan banding: {a.reason}</span>
            {a.review_note && <span className={styles.muted}>Catatan peninjau: {a.review_note}</span>}
            {a.restoration && <span className={styles.muted}>Pemulihan hak: {a.restoration}</span>}
            {a.can_decide && (
              <>
                <Action label="Kabulkan" token={token} path={`/appeals/${a.id}/decide`} body={{ result: "dikabulkan" }} ask={{ name: "note", label: "Catatan peninjau" }} done={done} />
                <Action label="Tolak banding" token={token} path={`/appeals/${a.id}/decide`} body={{ result: "ditolak" }} ask={{ name: "note", label: "Catatan peninjau" }} done={done} />
              </>
            )}
          </li>
        ))}
      </ul>
    </Card>
  );
}
