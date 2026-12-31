import { useState } from 'react';
import { ActivityIndicator, Pressable, Text } from 'react-native';

import { api, type Page } from './api';
import { useFetch } from './Events';
import { rupiah } from './finance';
import { Failed } from './Forum';
import { REPORT_KINDS, type Report, type ReportHead } from './shop-api';
import { Button, Card, styles } from './ui';

/** Laporan terbit. Server menentukan mana yang boleh dibaca, dengan atau tanpa login. */
export function OrgReports({ token }: { token: string | null }) {
  const [selected, setSelected] = useState<number | null>(null);
  const list = useFetch(() => api<Page<ReportHead>>('/org-reports', { token: token ?? undefined }), 'org-reports');

  if (selected !== null) {
    return <Detail key={selected} id={selected} token={token} back={() => setSelected(null)} />;
  }

  return (
    <Card title="Laporan organisasi">
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.text}>Belum ada laporan.</Text>
      ) : (
        list.data.data.map((report) => (
          <Pressable key={report.id} accessibilityRole="button" onPress={() => setSelected(report.id)} style={{ minHeight: 48 }}>
            <Text style={styles.subheading}>
              {REPORT_KINDS[report.kind]} · {report.organization.name}
            </Text>
            <Text style={styles.muted}>
              {report.period_start} s.d. {report.period_end} · versi {report.version}
            </Text>
          </Pressable>
        ))
      )}
      <Button secondary label="Muat ulang" onPress={list.reload} />
    </Card>
  );
}

function Detail({ id, token, back }: { id: number; token: string | null; back: () => void }) {
  const report = useFetch(() => api<{ data: Report }>(`/org-reports/${id}`, { token: token ?? undefined }), `${id}`);
  const data = report.data?.data;

  return (
    <Card title="Isi laporan">
      <Button secondary label="Kembali ke daftar" onPress={back} />
      {report.error && <Failed message={report.error} retry={report.reload} />}
      {!data ? (
        !report.error && <ActivityIndicator />
      ) : (
        <>
          <Text style={styles.subheading}>
            {REPORT_KINDS[data.kind]} · {data.organization.name}
          </Text>
          <Text style={styles.muted}>
            {data.period_start} s.d. {data.period_end} · versi {data.version}
          </Text>
          {data.revision_reason && <Text style={styles.text}>Alasan revisi: {data.revision_reason}</Text>}
          {data.narrative && <Text style={styles.text}>{data.narrative}</Text>}
          {data.content.summary && (
            <>
              <Text style={styles.text}>Pemasukan {rupiah(data.content.summary.income)}</Text>
              <Text style={styles.text}>Pengeluaran {rupiah(data.content.summary.expense)}</Text>
              <Text style={styles.text}>Saldo akhir {rupiah(data.content.summary.balance)}</Text>
            </>
          )}
          {data.content.income_lines?.map((line) => (
            <Text key={line.label} style={styles.muted}>
              {line.label}: {rupiah(line.amount)}
            </Text>
          ))}
          {data.content.expenses?.map((row, index) => (
            <Text key={index} style={styles.muted}>
              {row.date} {row.category}: {rupiah(row.amount)}
              {row.has_receipt ? '' : ' · tanpa bukti'}
            </Text>
          ))}
          {data.content.events?.map((event) => (
            <Text key={`${event.date}-${event.title}`} style={styles.text}>
              {event.date} {event.title} · hadir {event.attended}
            </Text>
          ))}
          {data.content.board?.map((row) => (
            <Text key={`${row.position}-${row.name}`} style={styles.text}>
              {row.position}: {row.name}
            </Text>
          ))}
        </>
      )}
    </Card>
  );
}
