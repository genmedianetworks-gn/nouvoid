"use client";

import Link from "next/link";
import { api } from "@/lib/api";
import { STATUS_LABELS } from "@/lib/cashbook";
import type { EventDetail, EventExpense } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form, Receipts } from "../parts";
import { Cash } from "./cash";

export function Spending({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Kas dan pengeluaran">
      {(event, token, changed, version) => (
        <>
          {event.can_view_cash && <Cash event={event} token={token} changed={changed} version={version} />}
          <Expenses event={event} token={token} changed={changed} version={version} />
        </>
      )}
    </EventPage>
  );
}

function Expenses({ event, token, changed, version }: { event: EventDetail; token: string; changed: () => void; version: number }) {
  const rows = useLoad(`expenses-${event.id}-${version}`, () => api<{ data: EventExpense[] }>(`/events/${event.id}/expenses`, { token }));
  const chapter = event.organization.type === "chapter";

  return (
    <>
      {event.can_submit_expense && (
        <Card title={chapter ? "Catat pengeluaran" : "Ajukan pengeluaran"}>
          {!chapter && (
            <p className={styles.muted}>
              Butuh persetujuan pengurus inti di halaman <Link href="/persetujuan">Persetujuan</Link>.
            </p>
          )}
          <Form
            button={chapter ? "Catat sebagai sudah dibayar" : "Ajukan"}
            fields={[
              { name: "category", label: "Kategori" },
              { name: "amount", label: "Nominal (rupiah)", type: "number" },
              { name: "recipient_name", label: "Penerima" },
              { name: "description", label: "Keterangan rinci" },
              { name: "is_beneficiary", label: "Saya penerima manfaatnya", type: "checkbox", required: false },
            ]}
            send={(body, key) => api(`/events/${event.id}/expenses`, { method: "POST", token, body, idempotencyKey: key })}
            done={changed}
          />
        </Card>
      )}
      <Card title="Daftar pengeluaran">
        <Loaded {...rows}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada pengeluaran.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((expense) => (
                  <li key={expense.id}>
                    <strong>{expense.category}</strong> · {rupiah(expense.amount)}
                    <span className={styles.muted}>
                      {STATUS_LABELS[expense.status] ?? expense.status} · kepada {expense.recipient_name}
                    </span>
                    <span className={styles.muted}>{expense.description}</span>
                    {expense.can_pay && (
                      <Action
                        label="Sudah dibayar, catat ke kas event"
                        act={() => api(`/expenses/${expense.id}/pay`, { method: "POST", token, body: {} })}
                        done={changed}
                      />
                    )}
                    <Receipts token={token} path={`/expenses/${expense.id}/receipts`} ids={expense.receipts} changed={changed} />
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
