"use client";

import { useState } from "react";
import { api, type Page } from "@/lib/api";
import { label, VIOLATIONS, type Report } from "@/lib/community";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Links, useSend } from "../komunitas/parts";
import { Shell } from "../registrasi/shell";

export function Moderation() {
  return <Shell title="Antrean moderasi" links={false}>{(token) => <Queue token={token} />}</Shell>;
}

function Queue({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const [queue, setQueue] = useState("mine");
  const reports = useLoad(`queue-${queue}-${version}`, () => api<Page<Report>>(`/moderation/reports?queue=${queue}`, { token }));

  return (
    <>
      <Links />
      <button type="button" className={styles.secondary} onClick={() => setQueue(queue === "mine" ? "all" : "mine")}>
        {queue === "mine" ? "Tampilkan semua yang bisa saya tangani" : "Hanya antrean saya"}
      </button>
      <Card title="Laporan terbuka">
        <Loaded {...reports}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Tidak ada laporan.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((r) => (
                  <Item key={r.id} token={token} report={r} changed={() => setVersion((n) => n + 1)} />
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
    </>
  );
}

function Item({ token, report, changed }: { token: string; report: Report; changed: () => void }) {
  const [note, setNote] = useState("");
  const [violation, setViolation] = useState("");
  const { busy, error, send } = useSend(token, changed);
  const actions =
    report.target_type === "user" ? ["tindak", "tolak"] : report.target_type === "listing" ? ["sembunyikan", "tolak"] : ["sembunyikan", "kunci", "tolak"];

  return (
    <li>
      <strong>
        {report.target_type} #{report.target_id}: {label(report.reason)}
      </strong>
      <span className={styles.muted}>
        {report.status} · {report.snapshot?.author_name}
      </span>
      <p>{report.snapshot?.title}</p>
      <p style={{ whiteSpace: "pre-wrap" }}>{report.snapshot?.body}</p>
      {report.note && <p>Catatan pelapor: {report.note}</p>}
      <div className={styles.form}>
        <label>
          Catatan keputusan
          <input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />
        </label>
        <label>
          Catat pelanggaran
          <select value={violation} onChange={(e) => setViolation(e.target.value)}>
            <option value="">Tidak dicatat</option>
            {VIOLATIONS.map((v) => (
              <option key={v} value={v}>
                {label(v)}
              </option>
            ))}
          </select>
        </label>
        {report.status === "baru" && (
          <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`/moderation/reports/${report.id}/review`)}>
            Tandai ditinjau
          </button>
        )}
        {actions.map((action) => (
          <button
            key={action}
            type="button"
            disabled={busy}
            onClick={() =>
              send(`/moderation/reports/${report.id}/resolve`, {
                action,
                note: note || null,
                violation_category: action === "tolak" ? null : violation || null,
              })
            }
          >
            {label(action)}
          </button>
        ))}
        {error && <p role="alert">{error}</p>}
      </div>
    </li>
  );
}
