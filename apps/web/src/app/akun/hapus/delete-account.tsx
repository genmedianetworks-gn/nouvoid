"use client";

import { useState, type FormEvent } from "react";
import { api, ApiError } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import { Card, Loaded } from "../../bukti/proof";
import { useToken } from "../../bukti/session";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Frame, SignIn } from "../../toko/parts";

type Deletion = {
  scheduled_for: string | null;
  wait_days: number;
  blockers: string[];
  invoices: { number: string; amount: number }[];
};

const date = (iso: string) => new Date(iso).toLocaleDateString("id-ID", { dateStyle: "long", timeZone: "Asia/Jakarta" });

export function DeleteAccount() {
  const token = useToken();

  return <Frame title="Hapus akun">{token ? <Status key={token} token={token} /> : <SignIn />}</Frame>;
}

function Status({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const deletion = useLoad(`deletion-${version}`, () => api<{ data: Deletion }>("/me/deletion", { token }));

  return (
    <Loaded {...deletion}>
      {({ data }) => <Content data={data} token={token} changed={() => setVersion((n) => n + 1)} />}
    </Loaded>
  );
}

function Content({ data, token, changed }: { data: Deletion; token: string; changed: () => void }) {
  const [password, setPassword] = useState("");
  const [sent, setSent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function run(action: () => Promise<void>) {
    setBusy(true);
    setError(null);
    try {
      await action();
    } catch (e) {
      setError((e as ApiError).message);
    }
    setBusy(false);
  }

  if (data.scheduled_for) {
    return (
      <Card title="Menunggu dihapus">
        <p>
          Akun ini akan dihapus pada <strong>{date(data.scheduled_for)}</strong>. Sampai tanggal itu Anda bisa masuk dan membaca,
          tetapi tidak bisa membuat apa pun.
        </p>
        {error && <p role="alert">{error}</p>}
        <button
          type="button"
          disabled={busy}
          onClick={() =>
            run(async () => {
              await api("/me/deletion", { method: "DELETE", token });
              changed();
            })
          }
        >
          Batalkan penghapusan
        </button>
      </Card>
    );
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const code = new FormData(event.currentTarget).get("code");
    run(async () => {
      if (!sent) {
        await api("/me/deletion/code", { method: "POST", token, body: { password } });
        setSent(true);
        return;
      }
      await api("/me/deletion", { method: "POST", token, body: { password, code } });
      changed();
    });
  }

  return (
    <>
      <Card title="Yang terjadi bila akun dihapus">
        <ul>
          <li>Berlaku {data.wait_days} hari setelah diajukan, dan bisa dibatalkan selama itu.</li>
          <li>Nama, email, telepon, profil, motor, foto, dan nomor WhatsApp Anda dihapus.</li>
          <li>Tulisan di forum dan ulasan tetap ada atas nama “Akun dihapus”.</li>
          <li>Catatan pembayaran, kas, jabatan, suara, dan keputusan tetap disimpan.</li>
        </ul>
        {data.invoices.length > 0 && (
          <>
            <p>Tagihan yang belum dibayar ini akan dibatalkan pada hari penghapusan:</p>
            <ul>
              {data.invoices.map((invoice) => (
                <li key={invoice.number}>
                  {invoice.number}: {rupiah(invoice.amount)}
                </li>
              ))}
            </ul>
          </>
        )}
      </Card>
      {data.blockers.length > 0 ? (
        <Card title="Belum bisa dihapus">
          <p>Selesaikan dulu:</p>
          <ul>
            {data.blockers.map((blocker) => (
              <li key={blocker}>{blocker}</li>
            ))}
          </ul>
        </Card>
      ) : (
        <Card title="Ajukan penghapusan">
          <form onSubmit={submit} className={styles.form}>
            <label>
              Password
              <input
                type="password"
                autoComplete="current-password"
                value={password}
                onChange={(event) => setPassword(event.target.value)}
                required
              />
            </label>
            {sent && (
              <label>
                Kode 6 angka dari email
                <input name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" maxLength={6} required />
              </label>
            )}
            {error && <p role="alert">{error}</p>}
            <button type="submit" disabled={busy}>
              {sent ? "Hapus akun saya" : "Kirim kode ke email"}
            </button>
          </form>
        </Card>
      )}
    </>
  );
}
