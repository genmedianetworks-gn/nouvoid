"use client";

import { api } from "@/lib/api";
import type { EventDetail, Income as Row } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { EventPage, Form, Receipts } from "../parts";

export function Income({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Donasi dan pemasukan lain">
      {(event, token, changed, version) => <Inner event={event} token={token} changed={changed} version={version} />}
    </EventPage>
  );
}

function Inner({ event, token, changed, version }: { event: EventDetail; token: string; changed: () => void; version: number }) {
  const rows = useLoad(`incomes-${event.id}-${version}`, () => api<{ data: Row[] }>(`/events/${event.id}/incomes`, { token }));

  return (
    <>
      {event.can_record_income ? (
        <Card title="Catat pemasukan">
          <Form
            button="Catat"
            fields={[
              { name: "category", label: "Jenis", type: "select", options: { donasi: "Donasi", pemasukan_lain: "Pemasukan lain" } },
              { name: "amount", label: "Nominal (rupiah)", type: "number" },
              { name: "received_on", label: "Tanggal diterima", type: "date" },
              { name: "donor_name", label: "Nama pemberi (boleh kosong)", required: false },
              { name: "description", label: "Keterangan" },
              { name: "bank_reference", label: "Referensi bank (bila ada)", required: false },
            ]}
            send={(body, key) => api(`/events/${event.id}/incomes`, { method: "POST", token, body, idempotencyKey: key })}
            done={changed}
          />
        </Card>
      ) : (
        <p>Kas event belum dibuat, atau akun ini tidak bisa mencatat pemasukan.</p>
      )}
      <Card title="Sudah tercatat">
        <Loaded {...rows}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada pemasukan.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((income) => (
                  <li key={income.id}>
                    <strong>{rupiah(income.amount)}</strong> · {income.donor_name ?? "Tanpa nama"}
                    <span className={styles.muted}>
                      {income.received_on} · {income.description}
                    </span>
                    <Receipts token={token} path={`/cash-incomes/${income.id}/receipts`} ids={income.receipts} changed={changed} />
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
