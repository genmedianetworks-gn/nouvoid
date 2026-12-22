"use client";

import { useState } from "react";
import { api, type Page } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import type { Grant } from "@/lib/governance";
import { REGISTRATION_LABELS, type ChapterRegistration, type MemberRegistration } from "@/lib/registration";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Shell, useAction } from "../registrasi/shell";

export function Queue() {
  return <Shell title="Antrean registrasi">{(token) => <Queues token={token} />}</Shell>;
}

type Props = { token: string; version: number; changed: () => void };

function Queues({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const props = { token, version, changed: () => setVersion((n) => n + 1) };

  return (
    <>
      <Members {...props} />
      <Chapters {...props} />
    </>
  );
}

function Members({ token, version, changed }: Props) {
  // Izin hanya dipakai untuk memilih antrean yang diminta; server tetap memeriksa.
  const queue = useLoad(`members-${version}`, async () => {
    const { data } = await api<{ data: Grant[] }>("/me/permissions", { token });
    const ids = data
      .filter((g) => g.permissions.some((p) => p.code === "member_registrations.decide"))
      .map((g) => g.organization.id);
    const pages = await Promise.all(
      [...new Set(ids)].map((id) =>
        api<Page<MemberRegistration>>(`/organizations/${id}/member-registrations`, { token }),
      ),
    );
    return pages.flatMap((page) => page.data);
  });

  return (
    <Card title="Registrasi anggota">
      <Loaded {...queue}>
        {(rows) =>
          rows.length === 0 ? (
            <p>Tidak ada pengajuan yang menunggu Anda.</p>
          ) : (
            <ul className={styles.list}>
              {rows.map((r) => (
                <li key={r.id}>
                  <strong>{r.applicant_name}</strong>
                  <span className={styles.muted}>
                    {r.type === "privater" ? `Privater, ${r.periods} periode` : r.organization.name} · {r.city} ·{" "}
                    {REGISTRATION_LABELS[r.status] ?? r.status}
                    {r.invoice ? ` · ${rupiah(r.invoice.amount)} (${r.invoice.status})` : " · tanpa biaya"}
                  </span>
                  <Actions
                    token={token}
                    changed={changed}
                    path={`/member-registrations/${r.id}`}
                    approve={r.can_approve ? { label: "Setujui", action: "approve" } : null}
                    reject={r.can_reject ? { action: "reject" } : null}
                  />
                </li>
              ))}
            </ul>
          )
        }
      </Loaded>
    </Card>
  );
}

function Chapters({ token, version, changed }: Props) {
  const queue = useLoad(`chapters-${version}`, () =>
    api<Page<ChapterRegistration>>("/chapter-registrations", { token }),
  );

  return (
    <Card title="Registrasi chapter">
      <Loaded {...queue}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Tidak ada pengajuan yang terlihat oleh Anda.</p>
          ) : (
            <ul className={styles.list}>
              {data.map((r) => {
                const stage = r.can_screen ? "screen" : r.can_moderate ? "moderate" : null;

                return (
                  <li key={r.id}>
                    <strong>{r.name}</strong>
                    <span className={styles.muted}>
                      {r.organization.name} · calon ketua {r.applicant_name} ·{" "}
                      {REGISTRATION_LABELS[r.status] ?? r.status}
                      {r.invoice ? ` · ${rupiah(r.invoice.amount)} (${r.invoice.status})` : ""}
                    </span>
                    <p>
                      {r.region}. Mandat: {r.mandate_basis}. Periode sampai {r.term_ends_on}.
                    </p>
                    <Actions
                      token={token}
                      changed={changed}
                      path={`/chapter-registrations/${r.id}`}
                      approve={
                        stage
                          ? { label: stage === "screen" ? "Lolos screening" : "Setujui", action: stage, decision: "setuju" }
                          : r.can_approve
                            ? { label: "Sahkan", action: "approve" }
                            : null
                      }
                      reject={
                        stage ? { action: stage, decision: "tolak" } : r.can_reject ? { action: "moderate", decision: "tolak" } : null
                      }
                    />
                  </li>
                );
              })}
            </ul>
          )
        }
      </Loaded>
    </Card>
  );
}

type Decision = { action: string; decision?: string };

function Actions({
  token,
  changed,
  path,
  approve,
  reject,
}: {
  token: string;
  changed: () => void;
  path: string;
  approve: (Decision & { label: string }) | null;
  reject: Decision | null;
}) {
  const [reason, setReason] = useState("");
  const { busy, error, send } = useAction(token, changed);

  return (
    <div className={styles.form}>
      {approve && (
        <button
          type="button"
          disabled={busy}
          onClick={() => send(`${path}/${approve.action}`, approve.decision ? { decision: approve.decision } : undefined)}
        >
          {approve.label}
        </button>
      )}
      {reject && (
        <>
          <label>
            Alasan penolakan
            <input value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} />
          </label>
          <button
            type="button"
            className={styles.secondary}
            disabled={busy || !reason.trim()}
            onClick={() => send(`${path}/${reject.action}`, { decision: reject.decision, reason })}
          >
            Tolak
          </button>
        </>
      )}
      {error && <p role="alert">{error}</p>}
    </div>
  );
}
