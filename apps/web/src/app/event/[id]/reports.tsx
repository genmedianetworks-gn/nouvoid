"use client";

import { useState } from "react";
import { api } from "@/lib/api";
import { EVENT_STATUS, wib, type EventDetail, type Report, type ReportHead } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { PRIZE_SOURCE, PRIZE_STATUS } from "@/lib/packages";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";

export function Reports({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Laporan event" login={false}>
      {(event, token, changed, version) => <Inner event={event} token={token} changed={changed} version={version} />}
    </EventPage>
  );
}

function Inner({ event, token, changed, version }: { event: EventDetail; token: string; changed: () => void; version: number }) {
  const [selected, setSelected] = useState<number | null>(null);
  const versions = useLoad(`versions-${event.id}-${version}`, () => api<{ data: ReportHead[] }>(`/events/${event.id}/reports`, { token }));

  return (
    <>
      {event.can_compose_report && (
        <Card title="Susun laporan">
          <Form
            button="Susun draf"
            fields={[{ name: "revision_reason", label: "Alasan revisi (wajib bila sudah pernah terbit)", required: false }]}
            send={async (body) => {
              const result = await api<{ data: Report }>(`/events/${event.id}/reports`, { method: "POST", token, body });
              setSelected(result.data.id);
            }}
            done={changed}
          />
        </Card>
      )}
      <Card title="Versi laporan">
        <Loaded {...versions}>
          {({ data }) => {
            const current = selected ?? data[0]?.id;
            if (!current) return <p>Belum ada laporan.</p>;
            return (
              <>
                <ul className={styles.list}>
                  {data.map((row) => (
                    <li key={row.id}>
                      <button type="button" className={row.id === current ? undefined : styles.secondary} onClick={() => setSelected(row.id)}>
                        Versi {row.version} · {row.status === "draf" ? "draf" : "terbit"}
                        {row.superseded && " (sudah direvisi)"}
                      </button>
                      {row.revision_reason && <span className={styles.muted}>Alasan revisi: {row.revision_reason}</span>}
                    </li>
                  ))}
                </ul>
                <Content key={`${current}-${version}`} id={current} token={token} changed={changed} />
              </>
            );
          }}
        </Loaded>
      </Card>
    </>
  );
}

function ProofLink({ id }: { id: number }) {
  return (
    <button
      type="button"
      className={styles.secondary}
      onClick={async () => {
        const result = await api<{ data: { url: string } }>(`/sponsorship-public-proofs/${id}/url`);
        window.open(result.data.url, "_blank", "noopener");
      }}
    >
      Lihat bukti
    </button>
  );
}

function Content({ id, token, changed }: { id: number; token: string; changed: () => void }) {
  const report = useLoad(`report-${id}`, () => api<{ data: Report }>(`/event-reports/${id}`, { token }));

  return (
    <Loaded {...report}>
      {({ data }) => {
        const { content } = data;
        return (
          <>
            <p>
              <strong>{content.event.title}</strong>
              <span className={styles.muted}>
                {content.event.organization.name} · {EVENT_STATUS[content.event.status]}
                {data.published_at && ` · terbit ${wib(data.published_at)}`}
              </span>
            </p>
            {data.changed_since_publish && <p role="status">Buku kas berubah setelah laporan ini terbit.</p>}
            <dl className={styles.facts}>
              <dt>Subsidi internal</dt>
              <dd>{rupiah(content.summary.subsidy)}</dd>
              <dt>Pemasukan (donasi, sponsor, tiket)</dt>
              <dd>{rupiah(content.summary.income)}</dd>
              <dt>Pengeluaran</dt>
              <dd>{rupiah(content.summary.expense)}</dd>
              <dt>Saldo</dt>
              <dd>{rupiah(content.summary.balance)}</dd>
              <dt>Hadir</dt>
              <dd>
                {content.attendance.attended} dari {content.attendance.registered} terdaftar
              </dd>
            </dl>
            <h3>Rencana dan realisasi</h3>
            <ul className={styles.list}>
              {content.budget.map((row) => (
                <li key={row.category}>
                  {row.category}: {rupiah(row.planned)} / {rupiah(row.actual)}
                </li>
              ))}
            </ul>
            <h3>Pemasukan</h3>
            <ul className={styles.list}>
              {content.incomes.map((row, i) => (
                <li key={i}>
                  {row.date} · {rupiah(row.net_amount)} · {row.donor_name ?? "Tanpa nama"}
                  {!row.has_receipt && <span className={styles.muted}>Tanpa bukti</span>}
                </li>
              ))}
            </ul>
            <h3>Pengeluaran</h3>
            <ul className={styles.list}>
              {content.expenses.map((row, i) => (
                <li key={i}>
                  {row.date} · {row.category} · {rupiah(row.net_amount)} · {row.recipient_name}
                  {!row.has_receipt && <span className={styles.muted}>Tanpa bukti</span>}
                </li>
              ))}
            </ul>
            {content.sponsors && (
              <>
                <h3>Sponsor: {rupiah(content.sponsors.total)}</h3>
                <ul className={styles.list}>
                  {content.sponsors.rows.map((row, i) => (
                    <li key={i}>
                      {row.name} · {row.tier} · {rupiah(row.amount)}
                      {row.payments.map((payment, j) => (
                        <span key={j} className={styles.muted}>
                          {payment.date} · {rupiah(payment.amount)} ·{" "}
                          {payment.proof_id ? <ProofLink id={payment.proof_id} /> : "terverifikasi"}
                        </span>
                      ))}
                    </li>
                  ))}
                </ul>
              </>
            )}
            {content.sponsor_goods && (
              <>
                <h3>Sponsor barang/jasa (taksiran {rupiah(content.sponsor_goods.total)}, tidak masuk saldo)</h3>
                <ul className={styles.list}>
                  {content.sponsor_goods.rows.map((row, i) => (
                    <li key={i}>
                      {row.name} · {row.tier} · {rupiah(row.value)} · {row.date}
                    </li>
                  ))}
                </ul>
              </>
            )}
            {content.tickets && (
              <>
                <h3>Tiket: {content.tickets.sold} terjual</h3>
                <p>
                  Nilai {rupiah(content.tickets.value)}, dikembalikan {rupiah(content.tickets.refunded_value)}, bersih{" "}
                  {rupiah(content.tickets.net)}.
                </p>
              </>
            )}
            {content.bundles && (
              <>
                <h3>Barang paket: {content.bundles.sold} paket</h3>
                <p>
                  Nilai {rupiah(content.bundles.goods_value)}
                  {content.bundles.shipping_value > 0 && `, termasuk ongkir ${rupiah(content.bundles.shipping_value)}`}. Dicatat terpisah dari tiket.
                </p>
                <ul className={styles.list}>
                  {content.bundles.rows.map((row, i) => (
                    <li key={i}>
                      {row.product_name} {row.size} {row.sleeve && `lengan ${row.sleeve}`} {row.color} · {row.quantity} · {rupiah(row.value)}
                    </li>
                  ))}
                </ul>
              </>
            )}
            {content.prizes && (
              <>
                <h3>Doorprize</h3>
                <ul className={styles.list}>
                  {content.prizes.map((row, i) => (
                    <li key={i}>
                      {row.name} × {row.quantity} · {PRIZE_STATUS[row.status]}
                      <span className={styles.muted}>
                        {PRIZE_SOURCE[row.source]}
                        {row.source_name && ` · ${row.source_name}`}
                        {row.estimated_value !== null && ` · taksiran ${rupiah(row.estimated_value)}, tidak masuk saldo`}
                      </span>
                      <span>Pemenang: {row.winners.map((winner) => winner.name).join(", ") || "-"}</span>
                    </li>
                  ))}
                </ul>
              </>
            )}
            {content.surplus_transfers?.map((row, i) => (
              <p key={i}>
                Sisa dana {rupiah(row.amount)} dipindah ke kas umum pada {row.date}
                {row.held_amount > 0 && `; ${rupiah(row.held_amount)} tetap di kas event sesuai perjanjian`}.
              </p>
            ))}
            {content.attendees && (
              <>
                <h3>Peserta hadir</h3>
                <p>{content.attendees.join(", ") || "-"}</p>
              </>
            )}
            {data.can_publish && (
              <Action label="Terbitkan laporan" act={() => api(`/reports/event/${id}/publish`, { method: "POST", token })} done={changed} />
            )}
          </>
        );
      }}
    </Loaded>
  );
}
