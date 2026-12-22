"use client";

import { useState, type FormEvent } from "react";
import { api, type Page } from "@/lib/api";
import {
  newKey,
  PURPOSE_OPTIONS,
  type CashAccount,
  type Expense,
  type FinanceOrganization,
} from "@/lib/cashbook";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Organizations, Screen, useAction, Voting } from "../kas/shared";

export function Expenses() {
  return (
    <Screen title="Pengajuan pengeluaran">
      {(token) => (
        <Organizations token={token} only={() => true}>
          {(row) => <ForOrganization token={token} row={row} />}
        </Organizations>
      )}
    </Screen>
  );
}

function ForOrganization({ token, row }: { token: string; row: FinanceOrganization }) {
  const id = row.organization.id;
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const expenses = useLoad(`expenses-${id}-${version}`, () =>
    api<Page<Expense>>(`/organizations/${id}/expenses`, { token }),
  );

  return (
    <>
      {row.can_submit && <SubmitForm key={version} token={token} row={row} changed={changed} />}
      <Card title="Daftar pengajuan">
        <Loaded {...expenses}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada pengajuan.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((expense) => (
                  <li key={expense.id}>
                    <strong>{expense.category}</strong>
                    <span className={styles.muted}>
                      {expense.account.name} · kepada {expense.recipient_name}
                      {expense.submitter_is_beneficiary && " · pengaju penerima manfaat"}
                    </span>
                    <p>{expense.description}</p>
                    <Voting token={token} path={`/expenses/${expense.id}`} request={expense} changed={changed} />
                    {expense.can_pay && <Pay token={token} id={expense.id} changed={changed} />}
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

/** Dipasang ulang setelah berhasil (lewat key), sehingga kunci kirimnya baru. */
function SubmitForm({ token, row, changed }: { token: string; row: FinanceOrganization; changed: () => void }) {
  const id = row.organization.id;
  const [key, setKey] = useState(newKey);
  const [purpose, setPurpose] = useState("operasional");
  const accounts = useLoad(`form-accounts-${id}`, () =>
    api<{ data: CashAccount[] }>(`/organizations/${id}/accounts`, { token }),
  );
  const { busy, error, run } = useAction(changed);
  const chapter = row.organization.type === "chapter";

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    run(() =>
      api(`/organizations/${id}/expenses`, {
        method: "POST",
        token,
        idempotencyKey: key,
        body: {
          account_id: Number(form.get("account_id")),
          purpose,
          category: form.get("category"),
          amount: Number(form.get("amount")),
          recipient_name: form.get("recipient_name"),
          description: form.get("description"),
          is_beneficiary: form.get("is_beneficiary") === "ya",
        },
      }),
    );
  }

  return (
    <Card title={chapter ? "Catat pengeluaran chapter" : "Ajukan pengeluaran"}>
      <Loaded {...accounts}>
        {({ data }) => (
          // Isi berubah berarti pengajuan baru: kunci kirim diganti.
          <form onSubmit={submit} onChange={() => setKey(newKey())} className={styles.form}>
            <label>
              Tujuan
              <select value={purpose} onChange={(event) => setPurpose(event.target.value)}>
                {Object.entries(PURPOSE_OPTIONS).map(([value, label]) => (
                  <option key={value} value={value}>
                    {label}
                  </option>
                ))}
              </select>
            </label>
            <label>
              Kas
              <select name="account_id" required>
                {data.map((account) => (
                  <option key={account.id} value={account.id}>
                    {account.name}
                  </option>
                ))}
              </select>
            </label>
            <label>
              Kategori
              <input name="category" maxLength={60} required />
            </label>
            <label>
              Nominal (rupiah)
              <input name="amount" type="number" min={1} step={1} required />
            </label>
            <label>
              Penerima
              <input name="recipient_name" maxLength={150} required />
            </label>
            <label>
              Keterangan
              <input name="description" maxLength={1000} required />
            </label>
            <label>
              Apakah Anda penerima manfaatnya?
              <select name="is_beneficiary" required defaultValue="">
                <option value="" disabled>
                  Pilih
                </option>
                <option value="tidak">Tidak</option>
                <option value="ya">Ya</option>
              </select>
            </label>
            {error && <p role="alert">{error}</p>}
            <button type="submit" disabled={busy}>
              {busy ? "Mengirim…" : chapter ? "Catat sebagai sudah dibayar" : "Ajukan"}
            </button>
          </form>
        )}
      </Loaded>
    </Card>
  );
}

function Pay({ token, id, changed }: { token: string; id: number; changed: () => void }) {
  const { busy, error, run } = useAction(changed);

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const reference = new FormData(event.currentTarget).get("bank_reference");
    run(() =>
      api(`/expenses/${id}/pay`, { method: "POST", token, body: { bank_reference: reference || null } }),
    );
  }

  return (
    <form onSubmit={submit} className={styles.form}>
      <label>
        Referensi bank (bila ada)
        <input name="bank_reference" maxLength={64} />
      </label>
      {error && <p role="alert">{error}</p>}
      <button type="submit" disabled={busy}>
        Sudah dibayar, catat ke buku kas
      </button>
    </form>
  );
}
