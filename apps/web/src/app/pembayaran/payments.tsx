"use client";

import { useEffect, useState, type FormEvent } from "react";
import { api, ApiError, type Page } from "@/lib/api";
import {
  PAYMENT_LABELS,
  PURPOSE_LABELS,
  rupiah,
  type InvoiceDetail,
  type Invoice,
  type Payment,
  type QueueItem,
} from "@/lib/finance";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { setToken, useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";

export function Payments() {
  const token = useToken();

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Pembuktian Stage 2A</h1>
      {token ? (
        <SignedIn key={token} token={token} />
      ) : (
        <Card title="Status login">
          <p>Masuk untuk melihat tagihan.</p>
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

function SignedIn({ token }: { token: string }) {
  // Naik setiap ada perubahan, agar daftar dan antrean dimuat ulang.
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);

  return (
    <>
      <button type="button" className={styles.secondary} onClick={() => setToken(null)}>
        Keluar
      </button>
      <Bills token={token} version={version} changed={changed} />
      <Queue token={token} version={version} changed={changed} />
    </>
  );
}

type Props = { token: string; version: number; changed: () => void };

function useExpiry(code: string | null) {
  useEffect(() => {
    if (code === "unauthenticated") setToken(null);
  }, [code]);
}

function Bills({ token, version, changed }: Props) {
  const [selected, setSelected] = useState<number | null>(null);
  const bills = useLoad(`bills-${version}`, () => api<Page<Invoice>>("/me/invoices", { token }));
  useExpiry(bills.state.kind === "error" ? bills.state.error.code : null);

  return (
    <Card title="Tagihan saya">
      <Loaded {...bills}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Belum ada tagihan.</p>
          ) : (
            <ul className={styles.list}>
              {data.map((invoice) => (
                <li key={invoice.id}>
                  <strong>{PURPOSE_LABELS[invoice.purpose] ?? invoice.purpose}</strong>
                  <span className={styles.muted}>
                    {invoice.number} · {invoice.payer_name} → {invoice.organization.name}
                  </span>
                  <p>
                    {rupiah(invoice.amount)} · {invoice.status}
                    {invoice.has_pending_payment ? " · menunggu verifikasi" : ""}
                  </p>
                  <button
                    type="button"
                    className={styles.secondary}
                    onClick={() => setSelected(selected === invoice.id ? null : invoice.id)}
                  >
                    {selected === invoice.id ? "Tutup" : "Detail"}
                  </button>
                  {selected === invoice.id && (
                    <Detail token={token} version={version} changed={changed} id={invoice.id} />
                  )}
                </li>
              ))}
            </ul>
          )
        }
      </Loaded>
    </Card>
  );
}

function Detail({ token, version, changed, id }: Props & { id: number }) {
  const detail = useLoad(`invoice-${id}-${version}`, () =>
    api<{ data: InvoiceDetail }>(`/invoices/${id}`, { token }),
  );

  return (
    <Loaded {...detail}>
      {({ data }) => (
        <>
          <dl className={styles.facts}>
            <dt>Sisa</dt>
            <dd>{rupiah(data.outstanding)}</dd>
            <dt>Jatuh tempo</dt>
            <dd>{data.due_at.slice(0, 10)}</dd>
            <dt>Transfer ke</dt>
            <dd>
              {data.account.bank_name} {data.account.account_number} a.n. {data.account.account_holder}
            </dd>
          </dl>
          {data.payments.map((payment) => (
            <div key={payment.id}>
              <PaymentSummary payment={payment} />
              <Proof token={token} id={payment.id} />
            </div>
          ))}
          {data.can_pay && <Upload token={token} invoice={data} changed={changed} />}
        </>
      )}
    </Loaded>
  );
}

function PaymentSummary({ payment }: { payment: Payment }) {
  return (
    <p>
      {rupiah(payment.amount)} · {payment.transferred_on} · {PAYMENT_LABELS[payment.status]}
      {payment.excess_amount > 0 && ` · lebih bayar ${rupiah(payment.excess_amount)}`}
      {payment.rejection_reason && ` · alasan: ${payment.rejection_reason}`}
    </p>
  );
}

function Upload({ token, invoice, changed }: { token: string; invoice: Invoice; changed: () => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    if (!form.get("bank_reference")) form.delete("bank_reference");
    setBusy(true);
    setError(null);
    try {
      await api(`/invoices/${invoice.id}/payments`, { method: "POST", token, body: form });
      changed();
    } catch (e) {
      setError((e as ApiError).message);
      setBusy(false);
    }
  }

  return (
    <form onSubmit={submit} className={styles.form}>
      <label>
        Nominal yang ditransfer
        <input name="amount" type="number" min={1} step={1} defaultValue={invoice.outstanding} required />
      </label>
      <label>
        Tanggal transfer
        <input name="transferred_on" type="date" required />
      </label>
      <label>
        Referensi bank (bila ada)
        <input name="bank_reference" maxLength={64} />
      </label>
      <label>
        Bukti transfer (gambar)
        <input name="proof" type="file" accept="image/jpeg,image/png,image/webp" required />
      </label>
      {error && <p role="alert">{error}</p>}
      <button type="submit" disabled={busy}>
        {busy ? "Mengunggah…" : "Unggah bukti"}
      </button>
    </form>
  );
}

function Proof({ token, id }: { token: string; id: number }) {
  const [url, setUrl] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  async function open() {
    setError(null);
    try {
      const { data } = await api<{ data: { url: string } }>(`/payments/${id}/proof-url`, { token });
      setUrl(data.url);
    } catch (e) {
      setError((e as ApiError).message);
    }
  }

  return (
    <>
      <button type="button" className={styles.secondary} onClick={url ? () => setUrl(null) : open}>
        {url ? "Sembunyikan bukti" : "Lihat bukti"}
      </button>
      {error && <p role="alert">{error}</p>}
      {/* Tautan sementara dan bertanda tangan: tidak boleh lewat optimasi gambar Next. */}
      {/* eslint-disable-next-line @next/next/no-img-element */}
      {url && <img src={url} alt="Bukti transfer" style={{ maxWidth: "100%", marginTop: 8 }} />}
    </>
  );
}

function Queue({ token, version, changed }: Props) {
  const queue = useLoad(`queue-${version}`, () => api<Page<QueueItem>>("/payments/pending", { token }));

  return (
    <Card title="Antrean verifikasi bendahara">
      <Loaded {...queue}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Tidak ada pembayaran yang menunggu Anda.</p>
          ) : (
            <ul className={styles.list}>
              {data.map((item) => (
                <li key={item.id}>
                  <strong>{item.invoice.payer_name}</strong>
                  <span className={styles.muted}>
                    {item.invoice.number} · {PURPOSE_LABELS[item.invoice.purpose]} · sisa{" "}
                    {rupiah(item.invoice.outstanding)}
                  </span>
                  <PaymentSummary payment={item} />
                  <Proof token={token} id={item.id} />
                  {item.can_verify ? (
                    <Decide token={token} item={item} changed={changed} />
                  ) : (
                    <p className={styles.muted}>Pembayaran Anda sendiri harus diperiksa orang lain.</p>
                  )}
                </li>
              ))}
            </ul>
          )
        }
      </Loaded>
    </Card>
  );
}

function Decide({ token, item, changed }: { token: string; item: QueueItem; changed: () => void }) {
  const [reference, setReference] = useState(item.bank_reference ?? "");
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function send(action: "verify" | "reject", body: unknown) {
    setBusy(true);
    setError(null);
    try {
      await api(`/payments/${item.id}/${action}`, { method: "POST", token, body });
      changed();
    } catch (e) {
      setError((e as ApiError).message);
      setBusy(false);
    }
  }

  return (
    <div className={styles.form}>
      <label>
        Referensi bank di mutasi
        <input value={reference} maxLength={64} onChange={(e) => setReference(e.target.value)} />
      </label>
      <button type="button" disabled={busy} onClick={() => send("verify", { bank_reference: reference || null })}>
        Verifikasi
      </button>
      <label>
        Alasan penolakan
        <input value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} />
      </label>
      <button
        type="button"
        className={styles.secondary}
        disabled={busy || !reason.trim()}
        onClick={() => send("reject", { reason })}
      >
        Tolak
      </button>
      {error && <p role="alert">{error}</p>}
    </div>
  );
}
