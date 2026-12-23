"use client";

import type { FormEvent } from "react";
import { api } from "@/lib/api";
import { newKey } from "@/lib/cashbook";
import styles from "../bukti/proof.module.css";
import { useAction } from "../kas/shared";

/** Unggah satu berkas beserta isian pendampingnya. */
export function FileForm({
  token,
  path,
  field,
  label,
  button,
  required = true,
  values = {},
  inputs = [],
  done,
}: {
  token: string;
  path: string;
  field: string;
  label: string;
  button: string;
  required?: boolean;
  values?: Record<string, string>;
  inputs?: { name: string; label: string; type?: string; value?: string | number }[];
  done: () => void;
}) {
  const { busy, error, run } = useAction(done);

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const body = new FormData(event.currentTarget);
    const file = body.get(field);
    if (file instanceof File && file.size === 0) body.delete(field);
    Object.entries(values).forEach(([name, value]) => body.set(name, value));
    run(() => api(path, { method: "POST", token, body, idempotencyKey: newKey() }));
  }

  return (
    <form onSubmit={submit} className={styles.form}>
      {inputs.map((input) => (
        <label key={input.name}>
          {input.label}
          <input name={input.name} type={input.type ?? "text"} defaultValue={input.value} required />
        </label>
      ))}
      <label>
        {label}
        <input type="file" name={field} accept="application/pdf,image/jpeg,image/png,image/webp" required={required} />
      </label>
      {error && <p role="alert">{error}</p>}
      <button type="submit" disabled={busy}>
        {busy ? "Mengirim…" : button}
      </button>
    </form>
  );
}
