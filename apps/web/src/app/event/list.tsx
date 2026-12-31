"use client";

import Link from "next/link";
import { useState } from "react";
import { api, type Page } from "@/lib/api";
import { EVENT_STATUS, TYPE_LABELS, wibParts, type EventSummary } from "@/lib/events";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Frame } from "./parts";

type Managed = Page<EventSummary> & { can_create_for: { id: number; name: string }[] };

export function Events({ rows }: { rows: EventSummary[] }) {
  if (rows.length === 0) return <p>Belum ada event.</p>;

  return (
    <ul className={`${styles.list} ${styles.dated}`}>
      {rows.map((event) => {
        const at = wibParts(event.starts_at);

        return (
          <li key={event.id}>
            <span className={styles.date}>
              <b>{at.day}</b>
              {at.month}
            </span>
            <div>
              <Link href={`/event/${event.id}`}>
                <strong>{event.title}</strong>
              </Link>
              <span className={styles.muted}>
                {at.weekday}, {at.time} di {event.location}
              </span>
              <span className={styles.muted}>
                {TYPE_LABELS[event.type]} oleh {event.organization.name}, {event.mode}, {EVENT_STATUS[event.status]?.toLowerCase()}
                {event.seats_left !== null && `, sisa ${event.seats_left} kursi`}
              </span>
            </div>
          </li>
        );
      })}
    </ul>
  );
}

export function List() {
  const token = useToken();
  const [when, setWhen] = useState("akan_datang");
  const events = useLoad(`events-${when}`, () => api<Page<EventSummary>>(`/events?when=${when}`));

  return (
    <Frame title="Agenda">
      <div className={styles.pager} role="group" aria-label="Tampilkan event">
        {[
          ["akan_datang", "Akan datang"],
          ["lampau", "Sudah lewat"],
        ].map(([value, label]) => (
          <button key={value} type="button" className={styles.secondary} aria-pressed={when === value} onClick={() => setWhen(value)}>
            {label}
          </button>
        ))}
      </div>
      <Card title="Event terbuka">
        <Loaded {...events}>{({ data }) => <Events rows={data} />}</Loaded>
      </Card>
      {token ? (
        <Mine token={token} />
      ) : (
        <Card title="Masuk (anggota atau panitia)">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </Frame>
  );
}

function Mine({ token }: { token: string }) {
  const managed = useLoad(`managed-${token}`, () => api<Managed>("/me/managed-events", { token }));

  return (
    <Card title="Event yang saya urus">
      <Loaded {...managed}>
        {(result) => (
          <>
            {result.can_create_for.length > 0 && <Link href="/event/baru">Buat event baru</Link>}{" "}
            <Link href="/persetujuan-event">Persetujuan event berbayar</Link> <Link href="/sponsor-saya">Sponsorship saya</Link>
            <Events rows={result.data} />
          </>
        )}
      </Loaded>
    </Card>
  );
}
