"use client";

import { useState } from "react";
import { api, type Page } from "@/lib/api";
import { ATTEND_STATUS, wib, type Attendee, type EventDetail } from "@/lib/events";
import { GOODS_STATUS, goodsText } from "@/lib/packages";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";

export function Attendees({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Daftar hadir dan check-in">
      {(event, token, changed, version) =>
        event.can_attend ? (
          <Inner event={event} token={token} changed={changed} version={version} />
        ) : (
          <p>Akun ini tidak bisa melihat daftar hadir.</p>
        )
      }
    </EventPage>
  );
}

type List = Page<Attendee> & { summary: { registered: number; attended: number } };

function Inner({ event, token, changed, version }: { event: EventDetail; token: string; changed: () => void; version: number }) {
  const [search, setSearch] = useState("");
  const [message, setMessage] = useState("");
  const list = useLoad(`attendees-${event.id}-${version}-${search}`, () =>
    api<List>(`/events/${event.id}/registrations?q=${encodeURIComponent(search)}`, { token }),
  );
  const running = event.status === "berjalan";
  const checkIn = async (body: Record<string, unknown>) => {
    const { data } = await api<{ data: Attendee }>(`/events/${event.id}/check-ins`, { method: "POST", token, body });
    setMessage(data.already_checked_in ? `${data.name} sudah check-in sebelumnya.` : `${data.name} tercatat hadir.`);
  };

  return (
    <>
      <Card title="Check-in">
        {running ? (
          <Form button="Check-in dengan kode" fields={[{ name: "code", label: "Kode kehadiran" }]} send={checkIn} done={changed} />
        ) : (
          <p>Check-in hanya saat event berjalan.</p>
        )}
        {message && <p role="status">{message}</p>}
      </Card>
      <Card title="Daftar hadir">
        <label>
          Cari nama atau 4 angka terakhir HP{" "}
          <input value={search} onChange={(e) => setSearch(e.target.value)} />
        </label>
        <Loaded {...list}>
          {({ data, summary }) => (
            <>
              <p>
                Terdaftar {summary.registered}, hadir {summary.attended}.
              </p>
              <ul className={styles.list}>
                {data.map((row) => (
                  <li key={row.id}>
                    <strong>{row.name}</strong>
                    <span className={styles.muted}>
                      {row.is_member ? "Anggota" : `Umum · HP …${row.phone_last4 ?? ""}`} · {ATTEND_STATUS[row.status]}
                      {row.checked_in_at && ` · ${wib(row.checked_in_at)} (${row.checkin_method === "qr" ? "QR" : "manual"})`}
                    </span>
                    {row.goods_status && (
                      <span className={styles.muted}>
                        Barang: {row.goods.map(goodsText).join(", ")} · {GOODS_STATUS[row.goods_status]}
                        {row.handover_method === "kirim" && " (dikirim ke alamat)"}
                      </span>
                    )}
                    {running && (row.status === "terdaftar" || row.status === "lunas") && (
                      <Action label="Tandai hadir" act={() => checkIn({ registration_id: row.id })} done={changed} />
                    )}
                  </li>
                ))}
              </ul>
              {data.length === 0 && <p>Tidak ada yang cocok.</p>}
            </>
          )}
        </Loaded>
      </Card>
    </>
  );
}
