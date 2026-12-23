"use client";

import { api } from "@/lib/api";
import { wib, type EventDetail } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import type { PaidRequest, TicketType } from "@/lib/sponsors";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";

export function Paid({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Event berbayar dan tiket" login={false}>
      {(event, token, changed, version) => <Inner event={event} token={token} changed={changed} version={version} />}
    </EventPage>
  );
}

type Props = { event: EventDetail; token: string; changed: () => void; version: number };

function Inner({ event, token, changed, version }: Props) {
  const post = (path: string, body?: unknown) => () => api(path, { method: "POST", token, body });

  return (
    <>
      <Card title="Mode event">
        <p>
          <strong>{event.mode === "berbayar" ? "Berbayar" : "Gratis"}</strong>
        </p>
        {event.can_change_mode && event.mode === "berbayar" && (
          <Action secondary label="Kembalikan menjadi gratis" act={post(`/events/${event.id}/mode`, { mode: "gratis" })} done={changed} />
        )}
        {event.can_change_mode && event.mode === "gratis" && !event.mode_needs_approval && (
          <Action label="Jadikan berbayar" act={post(`/events/${event.id}/mode`, { mode: "berbayar" })} done={changed} />
        )}
        {event.can_change_mode && event.mode === "gratis" && event.mode_needs_approval && (
          <Form
            button="Ajukan event berbayar"
            fields={[
              { name: "reason", label: "Alasan" },
              { name: "ticket_plan", label: "Rencana tiket dan harga" },
            ]}
            send={(body) => api(`/events/${event.id}/paid-requests`, { method: "POST", token, body })}
            done={changed}
          />
        )}
        {token && <Requests event={event} token={token} changed={changed} version={version} />}
      </Card>
      <Types event={event} token={token} changed={changed} version={version} />
    </>
  );
}

function Requests({ event, token, changed, version }: Props) {
  const list = useLoad(`paid-${event.id}-${version}`, () => api<{ data: PaidRequest[] }>(`/paid-requests?event_id=${event.id}`, { token }));

  return (
    <Loaded {...list}>
      {({ data }) => (
        <ul className={styles.list}>
          {data.map((row) => (
            <li key={row.id}>
              Pengajuan: <strong>{row.status}</strong>
              <span className={styles.muted}>
                {row.reason} · {row.ticket_plan}
                {row.decision_note && ` · ${row.decision_note}`}
              </span>
              {row.can_withdraw && (
                <Action secondary label="Tarik pengajuan" act={() => api(`/paid-requests/${row.id}/withdraw`, { method: "POST", token })} done={changed} />
              )}
            </li>
          ))}
        </ul>
      )}
    </Loaded>
  );
}

function Types({ event, token, changed, version }: Props) {
  const list = useLoad(`types-${event.id}-${version}-${token}-${event.mode}`, () =>
    api<{ data: TicketType[]; approved: boolean; can_manage: boolean; refund_policy: string }>(`/events/${event.id}/ticket-types`, { token }),
  );

  return (
    <Card title="Jenis tiket">
      <Loaded {...list}>
        {({ data, approved, can_manage, refund_policy }) => (
          <>
            {event.mode !== "berbayar" && <p>Event gratis tidak punya tiket.</p>}
            {event.mode === "berbayar" && !approved && <p role="status">Menunggu persetujuan. Penjualan belum bisa dibuka.</p>}
            <ul className={styles.list}>
              {data.map((type) => (
                <li key={type.id}>
                  <strong>
                    {type.name} · {rupiah(type.price)}
                  </strong>
                  <span className={styles.muted}>
                    Sisa {type.remaining} dari {type.quota} · bayar dalam {type.payment_hours} jam · jual {wib(type.sales_start_at)} sampai{" "}
                    {wib(type.sales_end_at)} · {type.status}
                  </span>
                  {can_manage && (
                    <Action
                      secondary
                      label={type.status === "dibuka" ? "Tutup penjualan" : "Buka penjualan"}
                      act={() => api(`/ticket-types/${type.id}/${type.status === "dibuka" ? "close" : "open"}`, { method: "POST", token })}
                      done={changed}
                    />
                  )}
                </li>
              ))}
            </ul>
            {data.length > 0 && <p className={styles.muted}>{refund_policy}</p>}
            {can_manage && event.mode === "berbayar" && (
              <details>
                <summary>Tambah jenis tiket</summary>
                <Form
                  button="Simpan jenis tiket"
                  fields={[
                    { name: "name", label: "Nama" },
                    { name: "price", label: "Harga", type: "number" },
                    { name: "quota", label: "Kuota", type: "number" },
                    { name: "payment_hours", label: "Batas bayar (jam)", type: "number", value: 24 },
                    { name: "sales_start_at", label: "Mulai dijual (WIB)", type: "datetime-local" },
                    { name: "sales_end_at", label: "Berakhir (WIB)", type: "datetime-local" },
                  ]}
                  send={(body) => api(`/events/${event.id}/ticket-types`, { method: "POST", token, body })}
                  done={changed}
                />
              </details>
            )}
          </>
        )}
      </Loaded>
    </Card>
  );
}
