"use client";

import { api, type Me } from "@/lib/api";
import { CLAIM_STATUS, type HeadClaim } from "@/lib/governance";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Action, OpenFile, SubmitForm } from "./actions";

export function HeadClaims({ token }: { token: string }) {
  const claims = useLoad("head-claims", () => api<{ data: HeadClaim[] }>("/head-claims", { token }));
  const me = useLoad("claim-me", () => api<{ data: Me }>("/me", { token }));
  const chapter = me.state.kind === "done" ? me.state.data.data.member?.organization : null;
  const done = claims.retry;

  return (
    <Card title="Pengakuan ketua chapter">
      <Loaded {...claims}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Belum ada klaim.</p>
          ) : (
            <ul className={styles.list}>
              {data.map((claim) => (
                <li key={claim.id}>
                  <strong>
                    {claim.member_name} · {claim.organization.name}
                  </strong>
                  <span className={styles.muted}>
                    {CLAIM_STATUS[claim.status] ?? claim.status} · {claim.term_starts_on} sampai {claim.term_ends_on}
                  </span>
                  <span className={styles.muted}>Dasar mandat: {claim.mandate_basis}</span>
                  {claim.rejection_reason && <span className={styles.muted}>Alasan ditolak: {claim.rejection_reason}</span>}
                  {claim.has_evidence && <OpenFile label="Lihat bukti" token={token} path={`/head-claims/${claim.id}/evidence-url`} />}
                  {(claim.can_screen || claim.can_moderate) && (
                    <>
                      <Action label="Setujui" token={token} path={`/head-claims/${claim.id}/${claim.can_screen ? "screen" : "moderate"}`} body={{ decision: "setuju" }} done={done} />
                      <Action label="Tolak" token={token} path={`/head-claims/${claim.id}/${claim.can_screen ? "screen" : "moderate"}`} body={{ decision: "tolak" }} ask={{ name: "reason", label: "Alasan penolakan" }} done={done} />
                    </>
                  )}
                  {claim.can_cancel && <Action label="Batalkan" token={token} path={`/head-claims/${claim.id}/cancel`} done={done} />}
                </li>
              ))}
            </ul>
          )
        }
      </Loaded>
      {chapter?.type === "chapter" && (
        <SubmitForm title={`Ajukan diri sebagai ketua ${chapter.name}`} token={token} path={`/organizations/${chapter.id}/head-claims`} submit="Ajukan" done={done}>
          <label>Dasar mandat<input name="mandate_basis" required /></label>
          <label>Nama periode<input name="term_name" required /></label>
          <label>Mulai<input name="term_starts_on" type="date" required /></label>
          <label>Selesai<input name="term_ends_on" type="date" required /></label>
          <label>Bukti (PDF atau gambar, boleh kosong)<input name="evidence" type="file" accept="application/pdf,image/*" /></label>
        </SubmitForm>
      )}
    </Card>
  );
}
