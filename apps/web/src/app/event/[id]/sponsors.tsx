"use client";

import { api } from "@/lib/api";
import type { EventDetail } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import type { Sponsorship, Tier } from "@/lib/sponsors";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";
import { SponsorshipCard } from "../sponsorship-card";

export function Sponsors({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Sponsor event" login={false}>
      {(event, token, changed, version) => <Inner event={event} token={token} changed={changed} version={version} />}
    </EventPage>
  );
}

type Props = { event: EventDetail; token: string; changed: () => void; version: number };

function Inner({ event, token, changed, version }: Props) {
  const tiers = useLoad(`tiers-${event.id}-${version}-${token}`, () =>
    api<{ data: Tier[]; can_manage: boolean }>(`/events/${event.id}/sponsorship-tiers`, { token }),
  );

  return (
    <>
      <Card title="Tingkat sponsor">
        <Loaded {...tiers}>
          {({ data, can_manage }) => (
            <>
              {data.length === 0 && <p>Belum ada tingkat sponsor.</p>}
              <ul className={styles.list}>
                {data.map((tier) => (
                  <li key={tier.id}>
                    <strong>{tier.name}</strong>
                    <span className={styles.muted}>
                      Minimal {rupiah(tier.min_amount)} · sisa {tier.remaining} dari {tier.quota}
                    </span>
                    <span className={styles.muted}>{tier.benefits.join("; ")}</span>
                    {can_manage && (
                      <Action
                        secondary
                        label="Hapus"
                        act={() => api(`/sponsorship-tiers/${tier.id}`, { method: "DELETE", token })}
                        done={changed}
                      />
                    )}
                  </li>
                ))}
              </ul>
              {can_manage && (
                <details>
                  <summary>Tambah tingkat</summary>
                  <Form
                    button="Simpan tingkat"
                    fields={[
                      { name: "name", label: "Nama tingkat" },
                      { name: "min_amount", label: "Dana minimal", type: "number" },
                      { name: "quota", label: "Kuota sponsor", type: "number" },
                      { name: "benefits", label: "Imbal balik (pisahkan dengan titik koma)" },
                    ]}
                    send={(body) =>
                      api(`/events/${event.id}/sponsorship-tiers`, {
                        method: "POST",
                        token,
                        body: { ...body, benefits: String(body.benefits).split(";").map((b) => b.trim()).filter(Boolean) },
                      })
                    }
                    done={changed}
                  />
                </details>
              )}
              {token && <Records event={event} token={token} changed={changed} version={version} tiers={data} />}
            </>
          )}
        </Loaded>
      </Card>
    </>
  );
}

function Records({ event, token, changed, version, tiers }: Props & { tiers: Tier[] }) {
  const list = useLoad(`sponsorships-${event.id}-${version}`, () =>
    api<{ data: Sponsorship[]; can_record: boolean }>(`/events/${event.id}/sponsorships`, { token }).catch(() => null),
  );

  return (
    <Loaded {...list}>
      {(result) =>
        result && (
          <>
            <h3>Sponsorship</h3>
            {result.data.length === 0 && <p>Belum ada sponsorship.</p>}
            <ul className={styles.list}>
              {result.data.map((row) => (
                <SponsorshipCard key={`${row.id}-${row.status}-${row.received_amount}`} row={row} token={token} changed={changed} />
              ))}
            </ul>
            {result.can_record && tiers.length > 0 && (
              <details>
                <summary>Catat sponsorship</summary>
                <Form
                  button="Catat penawaran"
                  fields={[
                    { name: "tier_id", label: "Tingkat", type: "select", options: Object.fromEntries(tiers.map((t) => [t.id, t.name])) },
                    { name: "kind", label: "Jenis", type: "select", options: { dana: "Dana", barang_jasa: "Barang/jasa" } },
                    { name: "committed_amount", label: "Nilai komitmen", type: "number" },
                    { name: "sponsor_name", label: "Nama sponsor" },
                    { name: "sponsor_email", label: "Email narahubung", required: false },
                    { name: "partner_id", label: "Nomor mitra (bila sponsor mitra)", type: "number", required: false },
                    { name: "surplus_transfer_allowed", label: "Perjanjian mengizinkan sisa dana masuk kas umum", type: "checkbox", required: false },
                  ]}
                  send={(body) => api(`/events/${event.id}/sponsorships`, { method: "POST", token, body })}
                  done={changed}
                />
              </details>
            )}
          </>
        )
      }
    </Loaded>
  );
}
