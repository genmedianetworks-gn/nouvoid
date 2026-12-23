"use client";

import { api } from "@/lib/api";
import { newKey } from "@/lib/cashbook";
import { wib, type EventDetail } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { DRAW_OUTCOME, PRIZE_SOURCE, PRIZE_STATUS, type Draw, type Prize, type PrizeList } from "@/lib/packages";
import type { Sponsorship } from "@/lib/sponsors";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";

export function Doorprize({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Doorprize" login={false}>
      {(event, token, changed, version) => <Inner event={event} token={token} changed={changed} version={version} />}
    </EventPage>
  );
}

type Props = { event: EventDetail; token: string; changed: () => void; version: number };

function Inner({ event, token, changed, version }: Props) {
  const list = useLoad(`prizes-${event.id}-${version}-${token}`, () => api<PrizeList>(`/events/${event.id}/prizes`, { token }));

  return (
    <Loaded {...list}>
      {(result) => (
        <>
          <Card title="Hadiah dan pemenang">
            {result.can_draw && <p role="status">{result.eligible_count} peserta sudah check-in dan berhak diundi.</p>}
            {result.data.length === 0 && <p>Belum ada hadiah.</p>}
            <ul className={styles.list}>
              {result.data.map((prize) => (
                <li key={prize.id}>
                  <strong>
                    {prize.name} × {prize.quantity} · {PRIZE_STATUS[prize.status]}
                  </strong>
                  <span className={styles.muted}>
                    {PRIZE_SOURCE[prize.source]}
                    {prize.source_name && ` · ${prize.source_name}`}
                    {prize.estimated_value !== null && ` · taksiran ${rupiah(prize.estimated_value)}`} · cara {prize.draw_method}
                  </span>
                  {prize.winners.map((winner) => (
                    <div key={winner.unit_no} className={styles.form}>
                      <span>
                        Unit {winner.unit_no}: {winner.name} ({DRAW_OUTCOME[winner.outcome]})
                      </span>
                      {result.can_draw && winner.outcome === "menunggu" && winner.draw_id && (
                        <Decide draw={winner.draw_id} manual={prize.draw_method === "manual"} token={token} changed={changed} />
                      )}
                    </div>
                  ))}
                  {result.can_manage && <Manage prize={prize} canDraw={result.can_draw} token={token} changed={changed} />}
                </li>
              ))}
            </ul>
          </Card>
          {result.can_manage && <AddPrize event={event} token={token} changed={changed} version={version} />}
          {token && <History event={event} token={token} version={version} />}
        </>
      )}
    </Loaded>
  );
}

function Manage({ prize, canDraw, token, changed }: { prize: Prize; canDraw: boolean; token: string; changed: () => void }) {
  const open = prize.status !== "gugur" && prize.status !== "diterima";

  return (
    <>
      {canDraw && prize.status === "siap" && prize.draw_method === "aplikasi" && (
        <Action
          label="Undi sekarang"
          act={() => api(`/event-prizes/${prize.id}/draws`, { method: "POST", token, idempotencyKey: newKey() })}
          done={changed}
        />
      )}
      {canDraw && prize.status === "siap" && prize.draw_method === "manual" && (
        <Form
          button="Catat pemenang"
          fields={[{ name: "registration_id", label: "Nomor pendaftaran pemenang (lihat daftar hadir)", type: "number" }]}
          send={(body, key) => api(`/event-prizes/${prize.id}/draws`, { method: "POST", token, body, idempotencyKey: key })}
          done={changed}
        />
      )}
      {open && (
        <details>
          <summary>{prize.source === "panitia" ? "Catat pengeluaran atau gugurkan" : "Gugurkan"}</summary>
          {prize.source === "panitia" && (
            <Form
              button="Hubungkan pengeluaran"
              fields={[{ name: "expense_id", label: "Nomor pengeluaran kas event", type: "number", value: prize.expense_id ?? undefined }]}
              send={(body) => api(`/event-prizes/${prize.id}`, { method: "PATCH", token, body })}
              done={changed}
            />
          )}
          <Form
            button="Gugurkan hadiah"
            fields={[{ name: "reason", label: "Alasan" }]}
            send={(body) => api(`/event-prizes/${prize.id}/void`, { method: "POST", token, body })}
            done={changed}
          />
        </details>
      )}
      {prize.status === "diterima" && prize.source === "panitia" && !prize.expense_id && (
        <Form
          button="Hubungkan pengeluaran"
          fields={[{ name: "expense_id", label: "Nomor pengeluaran kas event", type: "number" }]}
          send={(body) => api(`/event-prizes/${prize.id}`, { method: "PATCH", token, body })}
          done={changed}
        />
      )}
    </>
  );
}

function Decide({ draw, manual, token, changed }: { draw: number; manual: boolean; token: string; changed: () => void }) {
  return (
    <>
      <Action label="Hadiah diterima" act={() => api(`/prize-draws/${draw}/received`, { method: "POST", token })} done={changed} />
      <details>
        <summary>Pemenang tidak hadir</summary>
        <Form
          button="Catat tidak hadir dan undi ulang"
          fields={[
            { name: "reason", label: "Alasan" },
            ...(manual ? [{ name: "registration_id", label: "Nomor pendaftaran pengganti", type: "number" as const }] : []),
          ]}
          send={(body, key) => api(`/prize-draws/${draw}/redraw`, { method: "POST", token, body, idempotencyKey: key })}
          done={changed}
        />
      </details>
    </>
  );
}

function AddPrize({ event, token, changed, version }: Props) {
  const sponsors = useLoad(`prize-sponsors-${event.id}-${version}`, () =>
    api<{ data: Sponsorship[] }>(`/events/${event.id}/sponsorships`, { token }).catch(() => ({ data: [] as Sponsorship[] })),
  );

  return (
    <Card title="Tambah hadiah">
      <Loaded {...sponsors}>
        {({ data }) => (
          <Form
            button="Simpan hadiah"
            fields={[
              { name: "name", label: "Nama hadiah" },
              { name: "quantity", label: "Jumlah", type: "number", value: 1 },
              { name: "source", label: "Sumber", type: "select", options: PRIZE_SOURCE, value: "sumbangan" },
              {
                name: "sponsorship_id",
                label: "Sponsor barang (bila sumbernya sponsor)",
                type: "select",
                required: false,
                options: Object.fromEntries([
                  ["", "-"],
                  ...data.filter((s) => s.kind === "barang_jasa" && s.status !== "batal").map((s) => [s.id, s.sponsor_name]),
                ]),
              },
              { name: "donor_name", label: "Nama penyumbang", required: false },
              { name: "estimated_value", label: "Nilai taksiran", type: "number", required: false },
              { name: "draw_method", label: "Cara undian", type: "select", options: { aplikasi: "Diacak aplikasi", manual: "Dicatat manual" } },
            ]}
            send={(body) =>
              api(`/events/${event.id}/prizes`, {
                method: "POST",
                token,
                body: { ...body, sponsorship_id: body.sponsorship_id ? Number(body.sponsorship_id) : null },
              })
            }
            done={changed}
          />
        )}
      </Loaded>
    </Card>
  );
}

function History({ event, token, version }: { event: EventDetail; token: string; version: number }) {
  const list = useLoad(`draws-${event.id}-${version}`, () => api<{ data: Draw[] }>(`/events/${event.id}/draws`, { token }).catch(() => null));

  return (
    <Loaded {...list}>
      {(result) =>
        !result ? null : (
          <Card title="Riwayat undian">
            {result.data.length === 0 && <p>Belum ada undian.</p>}
            <ul className={styles.list}>
              {result.data.map((draw) => (
                <li key={draw.id}>
                  <strong>
                    {draw.prize} unit {draw.unit_no}, undian ke-{draw.attempt}: {draw.winner.name}
                  </strong>
                  <span className={styles.muted}>
                    {wib(draw.drawn_at)} · {draw.method} · {DRAW_OUTCOME[draw.outcome]}
                    {draw.redraw_reason && ` · ${draw.redraw_reason}`}
                  </span>
                  <details>
                    <summary>{draw.eligible_count} peserta berhak saat itu</summary>
                    <p>{draw.eligible.map((person) => person.name).join(", ")}</p>
                    {draw.seed && <p className={styles.muted}>Seed: {draw.seed}</p>}
                  </details>
                </li>
              ))}
            </ul>
          </Card>
        )
      }
    </Loaded>
  );
}
