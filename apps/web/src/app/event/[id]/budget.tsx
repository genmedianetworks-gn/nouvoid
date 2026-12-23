"use client";

import { api } from "@/lib/api";
import type { BudgetRow, EventDetail } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";

export function Budget({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Anggaran">
      {(event, token, changed, version) => <Inner event={event} token={token} changed={changed} version={version} />}
    </EventPage>
  );
}

function Inner({ event, token, changed, version }: { event: EventDetail; token: string; changed: () => void; version: number }) {
  const rows = useLoad(`budget-${event.id}-${version}`, () => api<{ data: BudgetRow[] }>(`/events/${event.id}/budget-lines`, { token }));

  return (
    <>
      <Card title="Rencana dan realisasi">
        <Loaded {...rows}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada anggaran.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((row) => (
                  <li key={row.id ?? row.category}>
                    <strong>{row.category}</strong>
                    <span className={styles.muted}>
                      Rencana {rupiah(row.planned)} · realisasi {rupiah(row.actual)}
                      {row.outside_plan && " · di luar rencana"}
                    </span>
                    {event.can_budget && row.id !== null && (
                      <Action secondary label="Hapus" act={() => api(`/budget-lines/${row.id}`, { method: "DELETE", token })} done={changed} />
                    )}
                  </li>
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
      {event.can_budget && (
        <Card title="Tambah rencana">
          <Form
            button="Simpan"
            fields={[
              { name: "category", label: "Kategori" },
              { name: "planned_amount", label: "Rencana (rupiah)", type: "number" },
              { name: "note", label: "Catatan", required: false },
            ]}
            send={(body) => api(`/events/${event.id}/budget-lines`, { method: "POST", token, body })}
            done={changed}
          />
        </Card>
      )}
    </>
  );
}
