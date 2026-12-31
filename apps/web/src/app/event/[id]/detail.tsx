"use client";

import Link from "next/link";
import { useState, useSyncExternalStore } from "react";
import { api } from "@/lib/api";
import { ATTEND_STATUS, type EventDetail, type MyRegistration } from "@/lib/events";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { ReasonForm, useAction } from "../../kas/shared";
import { eventFields } from "../event-form";
import { Action, EventPage, Form, Qr } from "../parts";

export function Detail({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Detail event" login={false}>
      {(event, token, changed, version) => (
        <>
          <Card title="Informasi">
            <dl className={styles.facts}>
              <dt>Lokasi</dt>
              <dd>{event.location}</dd>
              <dt>Biaya</dt>
              <dd>{event.mode === "berbayar" ? "Berbayar, beli tiket lewat aplikasi" : "Gratis"}</dd>
              <dt>Terdaftar</dt>
              <dd>
                {event.seats_taken}
                {event.quota !== null && ` dari ${event.quota}`}
              </dd>
            </dl>
            {event.description && <p>{event.description}</p>}
            {event.cancel_reason && <p role="status">Dibatalkan: {event.cancel_reason}</p>}
          </Card>
          {event.mode === "berbayar" ? null : token ? (
            <Member token={token} event={event} changed={changed} version={version} />
          ) : (
            <Guest event={event} changed={changed} />
          )}
          <p className={styles.subnav}>
            {event.can_attend && <Link href={`/event/${id}/peserta`}>Daftar hadir dan check-in</Link>}{" "}
            {event.can_manage_committee && <Link href={`/event/${id}/panitia`}>Panitia</Link>}{" "}
            {(event.can_budget || event.can_view_cash) && <Link href={`/event/${id}/anggaran`}>Anggaran</Link>}{" "}
            {(event.can_view_cash || event.can_submit_expense) && <Link href={`/event/${id}/pengeluaran`}>Kas dan pengeluaran</Link>}{" "}
            {(event.can_view_cash || event.can_record_income) && <Link href={`/event/${id}/pemasukan`}>Pemasukan</Link>}{" "}
            <Link href={`/event/${id}/laporan`}>Laporan</Link> <Link href={`/event/${id}/sponsor`}>Sponsor</Link>{" "}
            <Link href={`/event/${id}/doorprize`}>Doorprize</Link>{" "}
            {event.mode === "berbayar" && <Link href={`/event/${id}/paket`}>Paket dan ukuran</Link>}{" "}
            {(event.mode === "berbayar" || event.can_change_mode) && <Link href={`/event/${id}/berbayar`}>Berbayar dan tiket</Link>}{" "}
            {(event.can_attend || event.can_view_cash || event.can_record_refund) && (
              <Link href={`/event/${id}/penjualan`}>Penjualan dan pengembalian</Link>
            )}
          </p>
          <Manage token={token} event={event} changed={changed} />
        </>
      )}
    </EventPage>
  );
}

function Manage({ token, event, changed }: { token: string; event: EventDetail; changed: () => void }) {
  const { busy, error, run } = useAction(changed);
  const move = (step: string) => () => api(`/events/${event.id}/${step}`, { method: "POST", token });
  if (!event.can_open && !event.can_start && !event.can_finish && !event.can_cancel && !event.can_edit) return null;

  return (
    <Card title="Kelola event">
      {event.can_open && <Action label="Buka pendaftaran" act={move("open")} done={changed} />}
      {event.can_start && <Action label="Mulai event" act={move("start")} done={changed} />}
      {event.can_finish && <Action label="Selesaikan event" act={move("finish")} done={changed} />}
      {event.can_edit && (
        <details>
          <summary>Ubah data event</summary>
          <Form
            key={`${event.title}-${event.quota}-${event.starts_at}`}
            button="Simpan perubahan"
            // Jenis terkunci setelah dibuka; server menolak bila berubah.
            fields={eventFields(event).filter((f) => f.name !== "type" || event.status === "draf")}
            send={(body) => api(`/events/${event.id}`, { method: "PATCH", token, body })}
            done={changed}
          />
        </details>
      )}
      {event.can_cancel && (
        <ReasonForm
          label="Alasan membatalkan event"
          button="Batalkan event"
          busy={busy}
          onSubmit={(reason) => run(() => api(`/events/${event.id}/cancel`, { method: "POST", token, body: { reason } }))}
        />
      )}
      {error && <p role="alert">{error}</p>}
    </Card>
  );
}

function Ticket({ registration }: { registration: MyRegistration }) {
  return (
    <>
      <p>
        <strong>{ATTEND_STATUS[registration.status]}</strong>
        <span className={styles.muted}>Ini bukti daftar hadir, bukan tiket berbayar.</span>
      </p>
      {registration.qr && <Qr value={registration.qr} />}
    </>
  );
}

function Member({ token, event, changed, version }: { token: string; event: EventDetail; changed: () => void; version: number }) {
  const mine = useLoad(`mine-${event.id}-${version}`, () => api<{ data: MyRegistration[] }>("/me/event-registrations", { token }));

  return (
    <Card title="Daftar hadir saya">
      <Loaded {...mine}>
        {({ data }) => {
          const current = data.find((r) => r.id === event.my_registration_id);
          if (current) {
            return (
              <>
                <Ticket registration={current} />
                {current.can_cancel && (
                  <Action
                    secondary
                    label="Batal hadir"
                    act={() => api(`/event-registrations/${current.id}/cancel`, { method: "POST", token })}
                    done={changed}
                  />
                )}
              </>
            );
          }
          return event.can_register ? (
            <Form
              button="Saya akan hadir"
              fields={[{ name: "consent", label: "Saya setuju data saya dicatat untuk daftar hadir", type: "checkbox" }]}
              send={(body, key) => api(`/events/${event.id}/registrations`, { method: "POST", token, body, idempotencyKey: key })}
              done={changed}
            />
          ) : (
            <p>Pendaftaran tidak tersedia untuk akun ini.</p>
          );
        }}
      </Loaded>
    </Card>
  );
}

type Saved = { id: number; token: string };

/** Tamu tanpa akun: kode milik peserta disimpan di peramban ini (hanya halaman pembuktian). */
function Guest({ event, changed }: { event: EventDetail; changed: () => void }) {
  const storage = `nouvoid.hadir.${event.id}`;
  const [, setVersion] = useState(0);
  const raw = useSyncExternalStore(
    () => () => {},
    () => localStorage.getItem(storage),
    () => null,
  );
  const saved: Saved | null = raw ? JSON.parse(raw) : null;
  const store = (value: Saved | null) => {
    if (value) localStorage.setItem(storage, JSON.stringify(value));
    else localStorage.removeItem(storage);
    setVersion((n) => n + 1);
    changed();
  };

  return (
    <Card title="Daftar hadir tanpa akun">
      {saved ? (
        <GuestTicket saved={saved} forget={() => store(null)} />
      ) : event.registration_open ? (
        <Form
          trap
          button="Saya akan hadir"
          fields={[
            { name: "name", label: "Nama" },
            { name: "phone", label: "Nomor HP", type: "tel" },
            { name: "consent", label: "Saya setuju nama dan nomor HP disimpan sampai 90 hari setelah event", type: "checkbox" },
          ]}
          send={async (body, key) => {
            const result = await api<{ data: MyRegistration }>(`/public/events/${event.id}/registrations`, {
              method: "POST",
              body,
              idempotencyKey: key,
            });
            localStorage.setItem(storage, JSON.stringify({ id: result.data.id, token: result.data.token }));
          }}
          done={() => {
            setVersion((n) => n + 1);
            changed();
          }}
        />
      ) : (
        <p>Pendaftaran belum dibuka, sudah ditutup, atau penuh.</p>
      )}
    </Card>
  );
}

function GuestTicket({ saved, forget }: { saved: Saved; forget: () => void }) {
  const call = async <T,>(method: string) => {
    const response = await fetch(
      `${process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000"}/api/v1/public/event-registrations/${saved.id}`,
      { method, headers: { Accept: "application/json", "X-Registration-Token": saved.token }, cache: "no-store" },
    );
    const json = await response.json();
    if (!response.ok) throw new Error(json.message);
    return json as T;
  };
  const mine = useLoad(`guest-${saved.id}`, () => call<{ data: MyRegistration }>("GET"));

  return (
    <Loaded {...mine}>
      {({ data }) => (
        <>
          <Ticket registration={data} />
          {data.can_cancel && <Action secondary label="Batal hadir" act={() => call("DELETE")} done={forget} />}
          {data.status === "batal" && <Action secondary label="Daftar lagi" act={async () => {}} done={forget} />}
        </>
      )}
    </Loaded>
  );
}
