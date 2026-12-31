"use client";

import { api, type Page } from "@/lib/api";
import { label, type Report } from "@/lib/community";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Links } from "../komunitas/parts";
import { Shell } from "../registrasi/shell";

export function MyReports() {
  return <Shell title="Laporan saya" links={false}>{(token) => <List token={token} />}</Shell>;
}

function List({ token }: { token: string }) {
  const reports = useLoad("my-reports", () => api<Page<Report>>("/me/reports", { token }));

  return (
    <>
      <Links />
      <Card title="Laporan">
        <Loaded {...reports}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada laporan.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((r) => (
                  <li key={r.id}>
                    <strong>
                      {r.target_type} #{r.target_id}
                    </strong>
                    <span className={styles.muted}>
                      {label(r.reason)} · {r.status}
                    </span>
                  </li>
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
    </>
  );
}
