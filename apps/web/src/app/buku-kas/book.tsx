"use client";

import { useState } from "react";
import { api, type Page } from "@/lib/api";
import {
  newKey,
  type CashAccount,
  type FinanceOrganization,
  type Ledger,
  type LedgerEntry,
  type Reversal,
} from "@/lib/cashbook";
import { rupiah } from "@/lib/finance";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Organizations, ReasonForm, Screen, useAction, Voting } from "../kas/shared";

export function CashBook() {
  return (
    <Screen title="Buku kas">
      {(token) => (
        <Organizations token={token} only={(row) => row.can_view_book}>
          {(row) => <Book token={token} row={row} />}
        </Organizations>
      )}
    </Screen>
  );
}

function Book({ token, row }: { token: string; row: FinanceOrganization }) {
  const id = row.organization.id;
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const [selected, setSelected] = useState<number | null>(null);
  const accounts = useLoad(`accounts-${id}-${version}`, () =>
    api<{ data: CashAccount[] }>(`/organizations/${id}/accounts`, { token }),
  );
  const reversals = useLoad(`reversals-${id}-${version}`, () =>
    api<Page<Reversal>>(`/organizations/${id}/reversals`, { token }),
  );

  return (
    <>
      <Card title="Kas">
        <Loaded {...accounts}>
          {({ data }) => (
            <ul className={styles.list}>
              {data.map((account) => (
                <li key={account.id}>
                  <strong>{account.name}</strong> · {rupiah(account.balance ?? 0)}
                  <span className={styles.muted}>
                    {account.type} · {account.status}
                  </span>
                  <button
                    type="button"
                    className={styles.secondary}
                    onClick={() => setSelected(selected === account.id ? null : account.id)}
                  >
                    {selected === account.id ? "Tutup" : "Lihat mutasi"}
                  </button>
                  {selected === account.id && (
                    <Entries token={token} id={account.id} version={version} changed={changed} />
                  )}
                </li>
              ))}
            </ul>
          )}
        </Loaded>
      </Card>
      <Card title="Koreksi (entri pembalik)">
        <Loaded {...reversals}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada koreksi.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((reversal) => (
                  <li key={reversal.id}>
                    <strong>Membalik entri #{reversal.entry.id}</strong>
                    <p>Alasan: {reversal.reason}</p>
                    <Voting
                      token={token}
                      path={`/reversals/${reversal.id}`}
                      request={reversal}
                      changed={changed}
                    />
                    {reversal.can_record && <Record token={token} id={reversal.id} changed={changed} />}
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

function Record({ token, id, changed }: { token: string; id: number; changed: () => void }) {
  const { busy, error, run } = useAction(changed);

  return (
    <>
      <button
        type="button"
        disabled={busy}
        onClick={() => run(() => api(`/reversals/${id}/record`, { method: "POST", token }))}
      >
        Catat ke buku kas
      </button>
      {error && <p role="alert">{error}</p>}
    </>
  );
}

function Entries({
  token,
  id,
  version,
  changed,
}: {
  token: string;
  id: number;
  version: number;
  changed: () => void;
}) {
  const [page, setPage] = useState(1);
  const ledger = useLoad(`ledger-${id}-${page}-${version}`, () =>
    api<Ledger>(`/accounts/${id}/ledger?page=${page}`, { token }),
  );

  return (
    <Loaded {...ledger}>
      {({ data, summary, meta }) => (
        <>
          <dl className={styles.facts}>
            <dt>Saldo awal</dt>
            <dd>{rupiah(summary.opening_balance)}</dd>
            <dt>Pemasukan</dt>
            <dd>{rupiah(summary.income)}</dd>
            <dt>Pengeluaran</dt>
            <dd>{rupiah(summary.expense)}</dd>
            <dt>Saldo</dt>
            <dd>{rupiah(summary.balance)}</dd>
          </dl>
          {data.length === 0 && <p>Belum ada mutasi.</p>}
          <ul className={styles.list}>
            {data.map((entry) => (
              <li key={entry.id}>
                <strong>
                  {entry.direction === "masuk" ? "+" : "−"}
                  {rupiah(entry.amount)}
                </strong>
                <span className={styles.muted}>
                  #{entry.id} · {entry.entry_date} · {entry.kind}
                </span>
                <p>
                  {entry.description}
                  {entry.reason && ` · alasan: ${entry.reason}`}
                </p>
                {entry.can_reverse && <Reverse token={token} entry={entry} changed={changed} />}
              </li>
            ))}
          </ul>
          {meta.last_page > 1 && (
            <div className={styles.pager}>
              <button type="button" disabled={page === 1} onClick={() => setPage(page - 1)}>
                Sebelumnya
              </button>
              <button type="button" disabled={page === meta.last_page} onClick={() => setPage(page + 1)}>
                Berikutnya
              </button>
            </div>
          )}
        </>
      )}
    </Loaded>
  );
}

function Reverse({ token, entry, changed }: { token: string; entry: LedgerEntry; changed: () => void }) {
  const [open, setOpen] = useState(false);
  const [key] = useState(newKey);
  const { busy, error, run } = useAction(changed);

  if (!open) {
    return (
      <button type="button" className={styles.secondary} onClick={() => setOpen(true)}>
        Koreksi
      </button>
    );
  }

  return (
    <>
      <ReasonForm
        label={`Alasan membalik ${rupiah(entry.amount)}`}
        button="Ajukan entri pembalik"
        busy={busy}
        onSubmit={(reason) =>
          run(() =>
            api(`/ledger-entries/${entry.id}/reversals`, {
              method: "POST",
              token,
              idempotencyKey: key,
              body: { amount: entry.amount, reason },
            }),
          )
        }
      />
      {error && <p role="alert">{error}</p>}
    </>
  );
}
