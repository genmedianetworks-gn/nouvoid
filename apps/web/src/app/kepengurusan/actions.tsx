"use client";

import { useState, type FormEvent, type ReactNode } from "react";
import { api, ApiError } from "@/lib/api";
import styles from "../bukti/proof.module.css";

/** Satu tombol aksi; pesan penolakan server ditampilkan apa adanya. */
export function Action({ label, token, path, method = "POST", body, done, ask }: {
  label: string;
  token: string;
  path: string;
  method?: string;
  body?: Record<string, unknown>;
  done: () => void;
  /** Nama isian yang ditanyakan lebih dulu, misalnya alasan. */
  ask?: { name: string; label: string };
}) {
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function run() {
    const answer = ask ? window.prompt(ask.label) : null;
    if (ask && !answer) return;
    setBusy(true);
    setError(null);
    try {
      await api(path, { method, token, body: ask ? { ...body, [ask.name]: answer } : body });
      done();
    } catch (e) {
      setError((e as ApiError).message);
    }
    setBusy(false);
  }

  return (
    <>
      <button type="button" className={styles.secondary} disabled={busy} onClick={run}>
        {label}
      </button>
      {error && <p role="alert">{error}</p>}
    </>
  );
}

/** Formulir ringkas. Isian kosong tidak dikirim; berkas dikirim sebagai FormData. */
export function SubmitForm({ title, token, path, submit, done, children }: {
  title: string;
  token: string;
  path: string;
  submit: string;
  done: () => void;
  children: ReactNode;
}) {
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const element = event.currentTarget;
    const form = new FormData(element);
    for (const [key, value] of [...form.entries()]) {
      if (value === "" || (value instanceof File && value.size === 0)) form.delete(key);
    }
    const hasFile = [...form.values()].some((value) => value instanceof File);
    setBusy(true);
    setError(null);
    try {
      await api(path, { method: "POST", token, body: hasFile ? form : Object.fromEntries(form) });
      element.reset();
      done();
    } catch (e) {
      setError((e as ApiError).message);
    }
    setBusy(false);
  }

  return (
    <details>
      <summary>{title}</summary>
      <form onSubmit={send} className={styles.form}>
        {children}
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          {busy ? "Mengirim…" : submit}
        </button>
      </form>
    </details>
  );
}

/** Berkas privat: minta tautan sementara ke server, lalu buka. */
export function OpenFile({ label, token, path }: { label: string; token: string | null; path: string }) {
  const [error, setError] = useState<string | null>(null);

  async function open() {
    setError(null);
    try {
      const { data } = await api<{ data: { url: string } }>(path, { token });
      window.location.assign(data.url);
    } catch (e) {
      setError((e as ApiError).message);
    }
  }

  return (
    <>
      <button type="button" className={styles.secondary} onClick={open}>
        {label}
      </button>
      {error && <p role="alert">{error}</p>}
    </>
  );
}
