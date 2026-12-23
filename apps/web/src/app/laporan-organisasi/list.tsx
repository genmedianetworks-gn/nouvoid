"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { api, type Page } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import type { Grant } from "@/lib/governance";
import { REPORT_KINDS, type Report, type ReportHead } from "@/lib/shop";
import { Card, Loaded } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Form } from "../event/parts";
import { Frame, SignIn } from "../toko/parts";

export function List() {
  const token = useToken();
  const [kind, setKind] = useState("");
  const reports = useLoad(`org-reports-${kind}-${token}`, () => api<Page<ReportHead>>(`/org-reports${kind ? `?kind=${kind}` : ""}`, { token }));

  return (
    <Frame title="Laporan organisasi">
      <label>
        Jenis{" "}
        <select value={kind} onChange={(e) => setKind(e.target.value)}>
          <option value="">Semua</option>
          {Object.entries(REPORT_KINDS).map(([value, label]) => (
            <option key={value} value={value}>
              {label}
            </option>
          ))}
        </select>
      </label>
      <Card title="Laporan terbit">
        <Loaded {...reports}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada laporan.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((report) => (
                  <li key={report.id}>
                    <Link href={`/laporan-organisasi/${report.id}`}>
                      <strong>
                        {REPORT_KINDS[report.kind]} · {report.organization.name}
                      </strong>
                    </Link>
                    <span className={styles.muted}>
                      {report.period_start} s.d. {report.period_end} · versi {report.version}
                      {report.summary && ` · saldo ${rupiah(report.summary.balance)}`}
                    </span>
                  </li>
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
      {token ? <Compose token={token} /> : <SignIn title="Masuk untuk laporan internal atau menyusun" />}
    </Frame>
  );
}

function Compose({ token }: { token: string }) {
  const router = useRouter();
  const grants = useLoad("report-grants", () => api<{ data: Grant[] }>("/me/permissions", { token }));

  return (
    <Loaded {...grants}>
      {({ data }) => {
        // Pilihan yang ditawarkan saja; server tetap memutuskan boleh tidaknya.
        const options: Record<string, string> = {};
        for (const grant of data) {
          const codes = grant.permissions.map((p) => p.code);
          if (codes.includes("cash.record")) options[`${grant.organization.id}:keuangan`] = `Keuangan · ${grant.organization.name}`;
          if (codes.includes("reports.publish")) {
            options[`${grant.organization.id}:kegiatan`] = `Kegiatan · ${grant.organization.name}`;
            options[`${grant.organization.id}:kepengurusan`] = `Kepengurusan · ${grant.organization.name}`;
          }
        }
        if (Object.keys(options).length === 0) return null;

        return (
          <Card title="Susun laporan">
            <Form
              button="Buat draf"
              fields={[
                { name: "target", label: "Laporan", type: "select", options },
                { name: "period_start", label: "Dari", type: "date" },
                { name: "period_end", label: "Sampai", type: "date" },
                { name: "revision_reason", label: "Alasan revisi (bila periode ini sudah terbit)", required: false },
              ]}
              send={async ({ target, ...values }) => {
                const [organization, kind] = String(target).split(":");
                const result = await api<{ data: Report }>(`/organizations/${organization}/org-reports`, {
                  method: "POST",
                  token,
                  body: { ...values, kind },
                });
                router.push(`/laporan-organisasi/${result.data.id}`);
              }}
              done={() => {}}
            />
          </Card>
        );
      }}
    </Loaded>
  );
}
