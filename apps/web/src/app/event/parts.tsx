"use client";

import Link from "next/link";
import QRCode from "qrcode";
import { useEffect, useState, type FormEvent, type ReactNode, useRef } from "react";
import { api } from "@/lib/api";
import { newKey } from "@/lib/cashbook";
import { EVENT_STATUS, wib, type EventDetail } from "@/lib/events";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { setToken, useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { useAction } from "../kas/shared";

export function Frame({ title, children }: { title: string; children: ReactNode }) {
  const token = useToken();

  return (
    <main className={styles.page}>
      <p>
        <Link href="/event">Daftar event</Link>
      </p>
      <h1 className={styles.title}>{title}</h1>
      {children}
      {token && (
        <button type="button" className={styles.secondary} onClick={() => setToken(null)}>
          Keluar
        </button>
      )}
    </main>
  );
}

/** Kerangka halaman satu event. Halaman pengurus meminta login dulu. */
export function EventPage({
  id,
  title,
  login = true,
  children,
}: {
  id: string;
  title: string;
  login?: boolean;
  children: (event: EventDetail, token: string, changed: () => void, version: number) => ReactNode;
}) {
  const token = useToken();
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const event = useLoad(`event-${id}-${version}-${token}`, () => api<{ data: EventDetail }>(`/events/${id}`, { token }));
  // Isi lama tetap tampil saat memuat ulang, supaya isian dan pesan tidak hilang.
  const [shown, setShown] = useState<EventDetail | null>(null);
  if (event.state.kind === "done" && event.state.data.data !== shown) setShown(event.state.data.data);

  return (
    <Frame title={title}>
      {shown && String(shown.id) === id ? (
        <>
          <p>
            <Link href={`/event/${id}`}>{shown.title}</Link>
            <span className={styles.muted}>
              {shown.organization.name} · {wib(shown.starts_at)} · {EVENT_STATUS[shown.status]}
            </span>
          </p>
          {login && !token ? (
            <Card title="Masuk dulu">
              <LoginForm onDone={() => {}} />
            </Card>
          ) : (
            <div className={styles.form}>{children(shown, token ?? "", changed, version)}</div>
          )}
        </>
      ) : (
        <Loaded {...event}>{() => null}</Loaded>
      )}
    </Frame>
  );
}

export type Field = {
  name: string;
  label: string;
  type?: "text" | "number" | "date" | "datetime-local" | "tel" | "select" | "checkbox";
  options?: Record<string, string>;
  required?: boolean;
  value?: string | number;
};

/** Formulir sederhana. Kunci kirim diganti setiap isian berubah atau berhasil. */
export function Form({
  fields,
  button,
  send,
  done,
  trap,
}: {
  /** Formulir publik: ikutkan kolom jebakan bot dan lama pengisian. */
  trap?: boolean;
  fields: Field[];
  button: string;
  send: (values: Record<string, unknown>, key: string) => Promise<unknown>;
  done: () => void;
}) {
  const [key, setKey] = useState(newKey);
  // Diisi di browser saja: jam tidak boleh dibaca saat halaman dirender lebih dulu di server.
  const opened = useRef(0);
  useEffect(() => {
    opened.current = Date.now();
  }, []);
  const { busy, error, run } = useAction(() => {
    setKey(newKey());
    done();
  });

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    const values = Object.fromEntries(
      fields.map((field) => {
        const raw = String(data.get(field.name) ?? "");
        if (field.type === "checkbox") return [field.name, raw === "on"];
        if (raw === "") return [field.name, null];
        return [field.name, field.type === "number" ? Number(raw) : raw];
      }),
    );
    const guard = trap ? { website: String(data.get("website") ?? ""), form_ms: Date.now() - opened.current } : {};
    run(() => send({ ...values, ...guard }, key));
  }

  return (
    <form onSubmit={submit} onChange={() => setKey(newKey())} className={styles.form}>
      {trap && <input name="website" tabIndex={-1} autoComplete="off" aria-hidden="true" hidden />}
      {fields.map((field) => (
        <label key={field.name}>
          {field.label}
          {field.type === "select" ? (
            <select name={field.name} defaultValue={field.value} required={field.required ?? true}>
              {Object.entries(field.options ?? {}).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          ) : (
            <input
              name={field.name}
              type={field.type ?? "text"}
              defaultValue={field.value}
              required={field.required ?? true}
              min={field.type === "number" ? 0 : undefined}
            />
          )}
        </label>
      ))}
      {error && <p role="alert">{error}</p>}
      <button type="submit" disabled={busy}>
        {busy ? "Mengirim…" : button}
      </button>
    </form>
  );
}

/** Tombol satu aksi dengan pesan gagal dari server. */
export function Action({ label, act, done, secondary }: { label: string; act: () => Promise<unknown>; done: () => void; secondary?: boolean }) {
  const { busy, error, run } = useAction(done);

  return (
    <>
      <button type="button" disabled={busy} className={secondary ? styles.secondary : undefined} onClick={() => run(act)}>
        {label}
      </button>
      {error && <p role="alert">{error}</p>}
    </>
  );
}

export function Qr({ value }: { value: string }) {
  const [src, setSrc] = useState<string | null>(null);

  useEffect(() => {
    QRCode.toDataURL(value, { width: 240, margin: 1 }).then(setSrc);
  }, [value]);

  return (
    <>
      {/* eslint-disable-next-line @next/next/no-img-element -- gambar data URL buatan lokal */}
      {src && <img src={src} alt="QR kehadiran" width={240} height={240} />}
      <p className={styles.muted}>Kode: {value}</p>
    </>
  );
}

/** Unggah dan lihat foto nota di penyimpanan privat. */
export function Receipts({ token, path, ids, changed }: { token: string; path: string; ids: number[]; changed: () => void }) {
  const { busy, error, run } = useAction(changed);

  return (
    <>
      {ids.length === 0 && <span className={styles.muted}>Belum ada bukti.</span>}
      {ids.map((id, index) => (
        <button
          key={id}
          type="button"
          className={styles.secondary}
          onClick={() =>
            run(async () => {
              const result = await api<{ data: { url: string } }>(`/cash-receipts/${id}/url`, { token });
              window.open(result.data.url, "_blank", "noopener");
            })
          }
        >
          Lihat bukti {index + 1}
        </button>
      ))}
      <label>
        Unggah foto nota
        <input
          type="file"
          accept="image/jpeg,image/png,image/webp"
          disabled={busy}
          onChange={(event) => {
            const file = event.target.files?.[0];
            if (!file) return;
            const body = new FormData();
            body.append("image", file);
            run(() => api(path, { method: "POST", token, body }));
          }}
        />
      </label>
      {error && <p role="alert">{error}</p>}
    </>
  );
}
