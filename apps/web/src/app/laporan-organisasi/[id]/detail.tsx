"use client";

import Link from "next/link";
import { useState } from "react";
import { api } from "@/lib/api";
import { wib } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { REPORT_KINDS, type Report, type ReportHead } from "@/lib/shop";
import { Card, Loaded } from "../../bukti/proof";
import { useToken } from "../../bukti/session";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, Form } from "../../event/parts";
import { Frame } from "../../toko/parts";

export function Detail({ id }: { id: string }) {
  const token = useToken();
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const report = useLoad(`org-report-${id}-${version}-${token}`, () => api<{ data: Report }>(`/org-reports/${id}`, { token }));
  const versions = useLoad(`org-report-versions-${id}-${version}-${token}`, () =>
    api<{ data: ReportHead[] }>(`/org-reports/${id}/versions`, { token }),
  );

  return (
    <Frame title="Laporan">
      <Loaded {...report}>
        {({ data }) => (
          <>
            <Card title={`${REPORT_KINDS[data.kind]} · ${data.organization.name}`}>
              <span className={styles.muted}>
                {data.period_start} s.d. {data.period_end} · versi {data.version} ·{" "}
                {data.published_at ? `terbit ${wib(data.published_at)}` : "draf"}
              </span>
              {data.revision_reason && <p>Alasan revisi: {data.revision_reason}</p>}
              {data.changed_since_publish && <p role="status">Ada catatan kas baru untuk periode ini sejak laporan terbit.</p>}
              {data.narrative && <p>{data.narrative}</p>}
            </Card>
            <Content report={data} />
            {data.can_edit && token && (
              <Card title="Draf">
                <Form
                  button="Simpan uraian"
                  fields={[{ name: "narrative", label: "Uraian", required: false, value: data.narrative ?? "" }]}
                  send={(values) => api(`/org-reports/${data.id}`, { method: "PATCH", token, body: values })}
                  done={changed}
                />
                <p>Setelah terbit, isi tidak bisa diubah. Perbaikan menjadi versi baru.</p>
                <Action label="Terbitkan" act={() => api(`/org-reports/${data.id}/publish`, { method: "POST", token })} done={changed} />
              </Card>
            )}
          </>
        )}
      </Loaded>
      <Card title="Riwayat versi">
        <Loaded {...versions}>
          {({ data }) => (
            <ul className={styles.list}>
              {data.map((item) => (
                <li key={item.id}>
                  <Link href={`/laporan-organisasi/${item.id}`}>Versi {item.version}</Link>
                  <span className={styles.muted}>{item.published_at ? wib(item.published_at) : "draf"}</span>
                </li>
              ))}
            </ul>
          )}
        </Loaded>
      </Card>
    </Frame>
  );
}

function Content({ report }: { report: Report }) {
  const { content } = report;

  if (report.kind === "kegiatan") {
    return (
      <Card title="Kegiatan">
        {content.events?.length === 0 && <p>Tidak ada event pada periode ini.</p>}
        <ul className={styles.list}>
          {content.events?.map((event) => (
            <li key={`${event.date}-${event.title}`}>
              {event.title}
              <span className={styles.muted}>
                {event.date} · {event.status} · hadir {event.attended}
              </span>
            </li>
          ))}
        </ul>
      </Card>
    );
  }
  if (report.kind === "kepengurusan") {
    return (
      <Card title="Pengurus">
        <ul className={styles.list}>
          {content.board?.map((row) => (
            <li key={`${row.position}-${row.name}`}>
              {row.name}
              <span className={styles.muted}>
                {row.position}
                {row.unit && ` · ${row.unit}`}
              </span>
            </li>
          ))}
        </ul>
      </Card>
    );
  }

  return (
    <>
      <Card title="Ringkasan">
        <dl className={styles.facts}>
          <dt>Saldo awal</dt>
          <dd>{rupiah(content.opening_balance ?? 0)}</dd>
          <dt>Pemasukan</dt>
          <dd>{rupiah(content.summary?.income ?? 0)}</dd>
          <dt>Pengeluaran</dt>
          <dd>{rupiah(content.summary?.expense ?? 0)}</dd>
          <dt>Saldo akhir</dt>
          <dd>{rupiah(content.summary?.balance ?? 0)}</dd>
          {content.merchandise && (
            <>
              <dt>Untung merchandise</dt>
              <dd>{rupiah(content.merchandise.profit)}</dd>
            </>
          )}
        </dl>
      </Card>
      <Card title="Pemasukan">
        <ul className={styles.list}>
          {content.income_lines?.map((line) => (
            <li key={line.label}>
              {line.label}: {rupiah(line.amount)}
            </li>
          ))}
        </ul>
      </Card>
      <Card title="Pengeluaran">
        <ul className={styles.list}>
          {content.expenses?.map((row, index) => (
            <li key={index}>
              {row.category}: {rupiah(row.amount)}
              <span className={styles.muted}>
                {row.date} · {row.recipient}
                {row.reversal && " · koreksi"}
                {!row.has_receipt && " · tanpa bukti"}
              </span>
            </li>
          ))}
        </ul>
      </Card>
    </>
  );
}
