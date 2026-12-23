"use client";

import { api } from "@/lib/api";
import type { CashAccount } from "@/lib/cashbook";
import type { EventCash, EventDetail } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { ReasonForm, useAction } from "../../kas/shared";
import { Action, Form } from "../parts";

type Props = { event: EventDetail; token: string; changed: () => void; version: number };

/** Saldo, mutasi, pembuatan kas event, dan subsidi dari kas umum. */
export function Cash({ event, token, changed, version }: Props) {
  const cash = useLoad(`cash-${event.id}-${version}`, () => api<{ data: EventCash }>(`/events/${event.id}/cash`, { token }));
  const { busy, error, run } = useAction(changed);

  return (
    <Card title="Kas event">
      <Loaded {...cash}>
        {({ data }) =>
          data === null ? (
            <>
              <p>Kas event belum dibuat.</p>
              {event.can_create_cash && (
                <Action label="Buat kas event" act={() => api(`/events/${event.id}/cash`, { method: "POST", token })} done={changed} />
              )}
            </>
          ) : (
            <>
              <p>
                Saldo <strong>{rupiah(data.balance)}</strong>
                <span className={styles.muted}>Dana ini hanya untuk pengeluaran event ini.</span>
              </p>
              <ul className={styles.list}>
                {data.entries.map((entry) => (
                  <li key={entry.id}>
                    {entry.entry_date} · {entry.direction} {rupiah(entry.amount)} · {entry.category}
                    <span className={styles.muted}>{entry.description}</span>
                    {entry.can_reverse && (
                      <details>
                        <summary>Koreksi dengan entri pembalik</summary>
                        <ReasonForm
                          label="Alasan (membalik seluruh nominal)"
                          button="Balik entri"
                          busy={busy}
                          onSubmit={(reason) =>
                            run(() =>
                              api(`/ledger-entries/${entry.id}/reversals`, { method: "POST", token, body: { amount: entry.amount, reason } }),
                            )
                          }
                        />
                      </details>
                    )}
                  </li>
                ))}
              </ul>
              {error && <p role="alert">{error}</p>}
              {event.can_record_income && <Subsidy event={event} token={token} account={data.account.id} changed={changed} />}
            </>
          )
        }
      </Loaded>
    </Card>
  );
}

/** Hanya tampil bila server memberi daftar kas organisasi (bendahara organisasi). */
function Subsidy({ event, token, account, changed }: { event: EventDetail; token: string; account: number; changed: () => void }) {
  const accounts = useLoad(`subsidy-${event.id}`, () =>
    api<{ data: CashAccount[] }>(`/organizations/${event.organization.id}/accounts`, { token }),
  );
  const general = accounts.state.kind === "done" ? accounts.state.data.data.filter((a) => a.type === "umum") : [];
  if (general.length === 0) return null;

  return (
    <details>
      <summary>Subsidi dari kas umum</summary>
      <Form
        button="Pindahkan"
        fields={[
          { name: "amount", label: "Nominal (rupiah)", type: "number" },
          { name: "reason", label: "Alasan" },
        ]}
        send={(body, key) =>
          api(`/organizations/${event.organization.id}/transfers`, {
            method: "POST",
            token,
            idempotencyKey: key,
            body: { ...body, from_account_id: general[0].id, to_account_id: account },
          })
        }
        done={changed}
      />
    </details>
  );
}
