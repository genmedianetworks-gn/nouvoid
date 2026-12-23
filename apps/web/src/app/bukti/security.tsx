"use client";

import { useState, type FormEvent } from "react";
import { api, ApiError } from "@/lib/api";
import { Card } from "./proof";
import { setToken } from "./session";
import styles from "./proof.module.css";

/** Ganti password (perangkat lain ikut keluar) dan keluar dari semua perangkat. */
export function AccountSecurity({ token }: { token: string }) {
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);

  async function run(action: () => Promise<void>) {
    setBusy(true);
    setMessage(null);
    try {
      await action();
    } catch (e) {
      setMessage((e as ApiError).message);
    }
    setBusy(false);
  }

  function change(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    const data = new FormData(form);
    run(async () => {
      await api("/auth/change-password", {
        method: "POST",
        token,
        body: { current_password: data.get("current_password"), password: data.get("password") },
      });
      form.reset();
      setMessage("Password diganti. Perangkat lain sudah dikeluarkan.");
    });
  }

  return (
    <Card title="Keamanan akun">
      <form onSubmit={change} className={styles.form}>
        <label>
          Password lama
          <input name="current_password" type="password" autoComplete="current-password" required />
        </label>
        <label>
          Password baru (minimal 8 karakter)
          <input name="password" type="password" autoComplete="new-password" minLength={8} required />
        </label>
        <button type="submit" disabled={busy}>
          Ganti password
        </button>
      </form>
      {message && <p role="status">{message}</p>}
      <button
        type="button"
        className={styles.secondary}
        disabled={busy}
        onClick={() =>
          run(async () => {
            await api("/auth/logout-all", { method: "POST", token });
            setToken(null);
          })
        }
      >
        Keluar dari semua perangkat
      </button>
    </Card>
  );
}
