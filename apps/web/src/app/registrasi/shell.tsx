"use client";

import { useState, type ReactNode } from "react";
import { api, ApiError } from "@/lib/api";
import { Card, LoginForm } from "../bukti/proof";
import { setToken, useToken } from "../bukti/session";
import styles from "../bukti/proof.module.css";

/** Kerangka halaman pembuktian Stage 3A: login, keluar, dan tautan antar halaman. */
export function Shell({ title, children }: { title: string; children: (token: string) => ReactNode }) {
  const token = useToken();

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>{title}</h1>
      <p>
        <a href="/registrasi">Registrasi</a> · <a href="/antrean">Antrean</a> · <a href="/anggota">Anggota</a> ·{" "}
        <a href="/pembayaran">Pembayaran</a> · <a href="/iuran">Iuran</a>
      </p>
      {token ? (
        <div key={token} className={styles.form}>
          <button type="button" className={styles.secondary} onClick={() => setToken(null)}>
            Keluar
          </button>
          {children(token)}
        </div>
      ) : (
        <Card title="Status login">
          <p>Masuk untuk melanjutkan.</p>
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

/** Satu tombol aksi dengan status sibuk dan pesan error dari server. */
export function useAction(token: string, changed: () => void) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function send(path: string, body?: unknown, idempotencyKey?: string) {
    setBusy(true);
    setError(null);
    try {
      await api(path, { method: "POST", token, body, idempotencyKey });
      changed();
      return true;
    } catch (e) {
      setError((e as ApiError).message);
      return false;
    } finally {
      setBusy(false);
    }
  }

  return { busy, error, send };
}
