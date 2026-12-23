"use client";

import { useState, type FormEvent, type ReactNode } from "react";
import { api, ApiError } from "@/lib/api";
import styles from "../bukti/proof.module.css";

/** Seperti SubmitForm, tetapi isi kiriman disusun sendiri karena bersarang. Penolakan server ditampilkan apa adanya. */
export function ElectionForm({ title, token, path, submit, done, build, method = "POST", children }: {
  title: string;
  token: string;
  path: string;
  submit: string;
  done: () => void;
  build: (form: FormData) => unknown;
  method?: string;
  children: ReactNode;
}) {
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const element = event.currentTarget;
    setBusy(true);
    setError(null);
    try {
      await api(path, { method, token, body: build(new FormData(element)) });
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
