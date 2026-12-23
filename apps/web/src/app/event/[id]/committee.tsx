"use client";

import { api } from "@/lib/api";
import { ROLE_LABELS, type CommitteeRow, type EventDetail } from "@/lib/events";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";

export function Committee({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Panitia">
      {(event, token, changed, version) => <Inner event={event} token={token} changed={changed} version={version} />}
    </EventPage>
  );
}

function Inner({ event, token, changed, version }: { event: EventDetail; token: string; changed: () => void; version: number }) {
  const rows = useLoad(`committee-${event.id}-${version}`, () =>
    api<{ data: CommitteeRow[] }>(`/events/${event.id}/committee`, { token }),
  );
  const roles = Object.fromEntries(Object.entries(ROLE_LABELS).filter(([role]) => event.can_appoint_lead || role === "seksi" || role === "bendahara"));

  return (
    <>
      <Card title="Susunan panitia">
        <Loaded {...rows}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada panitia.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((row) => (
                  <li key={row.id}>
                    <strong>{row.name}</strong>
                    <span className={styles.muted}>
                      {ROLE_LABELS[row.role]}
                      {row.section_name && ` ${row.section_name}`} · {row.member_number}
                    </span>
                    {event.can_manage_committee && (
                      <Action
                        secondary
                        label="Keluarkan"
                        act={() => api(`/events/${event.id}/committee/${row.id}`, { method: "DELETE", token })}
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
      {event.can_manage_committee && (
        <Card title="Tambah panitia">
          <Form
            button="Tambahkan"
            fields={[
              { name: "member_number", label: "Nomor anggota" },
              { name: "role", label: "Peran", type: "select", options: roles },
              { name: "section_name", label: "Nama seksi (untuk seksi)", required: false },
            ]}
            send={(body) => api(`/events/${event.id}/committee`, { method: "POST", token, body })}
            done={changed}
          />
        </Card>
      )}
    </>
  );
}
