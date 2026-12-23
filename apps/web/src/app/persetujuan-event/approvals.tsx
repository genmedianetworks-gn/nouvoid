"use client";

import Link from "next/link";
import { useState } from "react";
import { api } from "@/lib/api";
import type { PaidRequest } from "@/lib/sponsors";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Frame } from "../event/parts";
import { ReasonForm, useAction } from "../kas/shared";

export function Approvals() {
  const token = useToken();
  const [version, setVersion] = useState(0);

  return (
    <Frame title="Persetujuan event berbayar">
      {token ? (
        <List token={token} version={version} changed={() => setVersion((n) => n + 1)} />
      ) : (
        <Card title="Masuk dulu">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </Frame>
  );
}

function List({ token, version, changed }: { token: string; version: number; changed: () => void }) {
  const list = useLoad(`approvals-${version}`, () => api<{ data: PaidRequest[] }>("/paid-requests", { token }));
  const { busy, error, run } = useAction(changed);
  const decide = (id: number, decision: string, note?: string) =>
    run(() => api(`/paid-requests/${id}/${decision}`, { method: "POST", token, body: { note } }));

  return (
    <Card title="Pengajuan">
      <Loaded {...list}>
        {({ data }) => (
          <ul className={styles.list}>
            {data.length === 0 && <li>Tidak ada pengajuan.</li>}
            {data.map((row) => (
              <li key={row.id}>
                <Link href={`/event/${row.event.id}`}>{row.event.title}</Link>
                <span className={styles.muted}>
                  {row.event.organization.name} · {row.status} · {row.reason} · {row.ticket_plan}
                </span>
                {row.can_decide && (
                  <>
                    <button type="button" disabled={busy} onClick={() => decide(row.id, "approve")}>
                      Setujui
                    </button>
                    <ReasonForm label="Alasan menolak" button="Tolak" busy={busy} onSubmit={(note) => decide(row.id, "reject", note)} />
                  </>
                )}
              </li>
            ))}
          </ul>
        )}
      </Loaded>
      {error && <p role="alert">{error}</p>}
    </Card>
  );
}
