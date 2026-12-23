"use client";

import Link from "next/link";
import { api, type Page } from "@/lib/api";
import { ATTEND_STATUS, type EventDetail } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { GOODS_STATUS, goodsText } from "@/lib/packages";
import type { EventRefund, SoldTicket } from "@/lib/sponsors";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";

export function Sales({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Penjualan tiket dan dana event">
      {(event, token, changed, version) => <Inner event={event} token={token} changed={changed} version={version} />}
    </EventPage>
  );
}

type List = Page<SoldTicket> & { summary: { waiting: number; paid: number; attended: number } };

function Inner({ event, token, changed, version }: { event: EventDetail; token: string; changed: () => void; version: number }) {
  const sold = useLoad(`sold-${event.id}-${version}`, () => api<List>(`/events/${event.id}/tickets`, { token }).catch(() => null));
  const refunds = useLoad(`refunds-${event.id}-${version}`, () =>
    api<{ data: EventRefund[] }>(`/events/${event.id}/refunds`, { token }).catch(() => null),
  );

  return (
    <>
      <Card title="Tiket">
        <Loaded {...sold}>
          {(result) =>
            result ? (
              <>
                <p>
                  Menunggu bayar {result.summary.waiting}, lunas {result.summary.paid}, hadir {result.summary.attended}.
                </p>
                <ul className={styles.list}>
                  {result.data.map((row) => (
                    <li key={row.id}>
                      <strong>{row.attendee_name}</strong>
                      <span className={styles.muted}>
                        {row.type} · {rupiah(row.price)} · {ATTEND_STATUS[row.status]} · {row.invoice_number}
                        {row.payment_pending && " · bukti menunggu diperiksa"}
                      </span>
                      {row.goods_status && (
                        <span className={styles.muted}>
                          {row.goods.map(goodsText).join(", ")} · {row.handover_method === "kirim" ? "kirim ke alamat" : "ambil di lokasi"} ·{" "}
                          {GOODS_STATUS[row.goods_status]}
                          {row.tracking_number && ` · ${row.courier} ${row.tracking_number}`}
                          {row.recipient && ` · ${row.recipient.name}, ${row.recipient.phone}, ${row.recipient.address}`}
                        </span>
                      )}
                      {row.can_hand_over &&
                        (row.handover_method === "kirim" ? (
                          <Form
                            button="Tandai dikirim"
                            fields={[
                              { name: "courier", label: "Kurir" },
                              { name: "tracking_number", label: "Nomor resi" },
                            ]}
                            send={(body) => api(`/tickets/${row.id}/goods/hand-over`, { method: "POST", token, body: { ...body, status: "dikirim" } })}
                            done={changed}
                          />
                        ) : (
                          <Action
                            secondary
                            label="Tandai diambil"
                            act={() => api(`/tickets/${row.id}/goods/hand-over`, { method: "POST", token, body: { status: "diambil" } })}
                            done={changed}
                          />
                        ))}
                    </li>
                  ))}
                </ul>
                <p>
                  <Link href="/pembayaran">Verifikasi pembayaran</Link>
                </p>
              </>
            ) : (
              <p>Akun ini tidak bisa melihat penjualan.</p>
            )
          }
        </Loaded>
      </Card>
      <Card title="Pengembalian">
        <Loaded {...refunds}>
          {(result) =>
            !result?.data.length ? (
              <p>Tidak ada pengembalian.</p>
            ) : (
              <ul className={styles.list}>
                {result.data.map((row) => (
                  <li key={row.id}>
                    <strong>
                      {row.name} · {rupiah(row.amount)}
                    </strong>
                    <span className={styles.muted}>
                      {row.kind} · {row.status.replace("_", " ")}
                    </span>
                    {row.can_record && (
                      <Form
                        button="Catat sudah dikembalikan"
                        fields={[
                          ...(row.can_reduce
                            ? [
                                { name: "amount", label: "Nilai dikembalikan", type: "number" as const, value: row.amount },
                                { name: "note", label: "Alasan bila dikurangi", required: false },
                              ]
                            : []),
                          { name: "bank_reference", label: "Referensi bank" },
                          { name: "refunded_on", label: "Tanggal transfer", type: "date" as const },
                        ]}
                        send={(body) => api(`/event-refunds/${row.id}/record`, { method: "POST", token, body })}
                        done={changed}
                      />
                    )}
                  </li>
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
      {event.can_transfer_surplus && (
        <Card title="Sisa dana">
          <p>Sisa dana dipindahkan ke kas umum setelah laporan terbit dan semua kewajiban selesai.</p>
          <Action
            label="Pindahkan sisa dana ke kas umum"
            act={() => api(`/events/${event.id}/surplus-transfers`, { method: "POST", token, idempotencyKey: `sisa-${event.id}-${version}` })}
            done={changed}
          />
        </Card>
      )}
    </>
  );
}
