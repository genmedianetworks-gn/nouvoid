"use client";

import Link from "next/link";
import { useState, type FormEvent, useEffect, useRef } from "react";
import { api, ApiError } from "@/lib/api";
import { Card } from "../bukti/proof";
import { setToken, useToken } from "../bukti/session";
import styles from "../bukti/proof.module.css";
import { Frame } from "../toko/parts";

/** Dua langkah untuk daftar akun dan lupa password: minta kode, lalu masukkan kode. */
export function CodeFlow({ mode }: { mode: "daftar" | "reset" }) {
  const token = useToken();
  const [email, setEmail] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Diisi di browser saja: jam tidak boleh dibaca saat halaman dirender lebih dulu di server.
  const opened = useRef(0);
  useEffect(() => {
    opened.current = Date.now();
  }, []);
  const [error, setError] = useState<string | null>(null);
  const title = mode === "daftar" ? "Buat akun" : "Lupa password";

  async function submit(event: FormEvent<HTMLFormElement>, action: (form: FormData) => Promise<void>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setBusy(true);
    setError(null);
    try {
      await action(form);
    } catch (e) {
      setError((e as ApiError).message);
    }
    setBusy(false);
  }

  const request = async (form: FormData) => {
    const address = String(form.get("email"));
    await api(mode === "daftar" ? "/auth/register" : "/auth/forgot-password", {
      method: "POST",
      body:
        mode === "daftar"
          ? {
              name: form.get("name"),
              email: address,
              password: form.get("password"),
              privacy_accepted: form.get("privacy_accepted") === "on",
              website: form.get("website"),
              form_ms: Date.now() - opened.current,
            }
          : { email: address },
    });
    setEmail(address);
  };

  const confirm = async (form: FormData) => {
    const result = await api<{ data: { token: string } }>(mode === "daftar" ? "/auth/verify-email" : "/auth/reset-password", {
      method: "POST",
      body: { email, code: form.get("code"), device_name: "web", ...(mode === "reset" ? { password: form.get("password") } : {}) },
    });
    setToken(result.data.token);
  };

  return (
    <Frame title={title}>
      {token ? (
        <Card title="Berhasil">
          <p>Anda sudah masuk.</p>
          <Link href="/merchandise">Lihat merchandise</Link>
        </Card>
      ) : email === null ? (
        <Card title={title}>
          <form onSubmit={(event) => submit(event, request)} className={styles.form}>
            {mode === "daftar" && (
              <label>
                Nama
                <input name="name" maxLength={100} autoComplete="name" required />
              </label>
            )}
            {/* Kolom jebakan untuk bot; tidak terlihat dan tidak dibaca pembaca layar. */}
            <input name="website" tabIndex={-1} autoComplete="off" aria-hidden="true" hidden />
            <label>
              Email
              <input name="email" type="email" autoComplete="email" required />
            </label>
            {mode === "daftar" && (
              <>
                <label>
                  Password (minimal 8 karakter)
                  <input name="password" type="password" autoComplete="new-password" minLength={8} required />
                </label>
                <label>
                  <input name="privacy_accepted" type="checkbox" required />
                  Saya setuju data saya (nama, email, dan alamat kirim pesanan) dipakai untuk mengurus akun dan pesanan.
                </label>
              </>
            )}
            {error && <p role="alert">{error}</p>}
            <button type="submit" disabled={busy}>
              {busy ? "Mengirim…" : "Kirim kode"}
            </button>
          </form>
        </Card>
      ) : (
        <Card title="Masukkan kode">
          <p>Bila bisa diproses, kode 6 angka sudah dikirim ke {email}.</p>
          <form onSubmit={(event) => submit(event, confirm)} className={styles.form}>
            <label>
              Kode
              <input name="code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" maxLength={6} required />
            </label>
            {mode === "reset" && (
              <label>
                Password baru
                <input name="password" type="password" autoComplete="new-password" minLength={8} required />
              </label>
            )}
            {error && <p role="alert">{error}</p>}
            <button type="submit" disabled={busy}>
              {busy ? "Memeriksa…" : "Lanjutkan"}
            </button>
            <button type="button" className={styles.secondary} onClick={() => setEmail(null)}>
              Ganti email
            </button>
          </form>
        </Card>
      )}
    </Frame>
  );
}
