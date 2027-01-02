"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { api } from "@/lib/api";
import { label, REPORT_REASONS, type Photo, type Reactions, type Rules } from "@/lib/community";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";

export function Links() {
  return (
    <p className={styles.subnav}>
      <Link href="/forum">Threads</Link>
      <Link href="/listing">Marketplace</Link>
      <Link href="/laporan">Laporan saya</Link>
      <Link href="/moderasi">Moderasi</Link>
    </p>
  );
}

/** Aksi ke API dengan status sibuk dan pesan error dari server. */
export function useSend(token: string, changed: () => void) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function run(work: () => Promise<unknown>) {
    setBusy(true);
    setError(null);
    try {
      await work();
      changed();
      return true;
    } catch (e) {
      setError((e as Error).message);
      return false;
    } finally {
      setBusy(false);
    }
  }
  const send = (path: string, body?: unknown, method = "POST", idempotencyKey?: string) =>
    run(() => api(path, { method, token, body, idempotencyKey }));

  return { busy, error, send, run };
}

export function RulesCard({ token, version, changed }: { token: string; version: number; changed: () => void }) {
  const rules = useLoad(`rules-${version}`, () => api<{ data: Rules }>("/community/rules", { token }));
  const { busy, error, send } = useSend(token, changed);

  if (rules.state.kind !== "done" || rules.state.data.data.accepted) return null;

  return (
    <Card title="Aturan komunitas">
      <Loaded {...rules}>
        {({ data }) => (
          <>
            <ol>
              {data.rules.map((rule) => (
                <li key={rule}>{rule}</li>
              ))}
            </ol>
            <button type="button" disabled={busy} onClick={() => send("/community/rules/accept", { version: data.version })}>
              Saya setuju
            </button>
          </>
        )}
      </Loaded>
      {error && <p role="alert">{error}</p>}
    </Card>
  );
}

export function Gallery({ photos }: { photos: Photo[] }) {
  return (
    <div data-gallery="" style={{ display: "grid", gridTemplateColumns: "repeat(auto-fill, minmax(min(200px, 100%), 1fr))", gap: 8 }}>
      {photos.map((photo) => (
        <a key={photo.id} href={photo.variants.full.url} target="_blank" rel="noreferrer">
          {/* URL sementara dari API, tidak lewat pengoptimal gambar Next. */}
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={photo.variants.thumb.url} alt={photo.alt_text ?? "Foto"} loading="lazy" width={400} height={300} className="media" />
        </a>
      ))}
    </div>
  );
}

export function ReactionBar({
  token,
  path,
  reactions,
  mine,
  changed,
}: {
  token: string;
  path: string;
  reactions: Reactions;
  mine: string | null;
  changed: () => void;
}) {
  const { busy, error, send } = useSend(token, changed);

  return (
    <div style={{ display: "flex", flexWrap: "wrap", gap: 8 }}>
      {(Object.keys(reactions) as (keyof Reactions)[]).map((type) => (
        <button
          key={type}
          type="button"
          className={mine === type ? undefined : styles.secondary}
          aria-pressed={mine === type}
          disabled={busy}
          onClick={() => (mine === type ? send(path, undefined, "DELETE") : send(path, { type }, "PUT"))}
        >
          {label(type)} {reactions[type]}
        </button>
      ))}
      {error && <p role="alert">{error}</p>}
    </div>
  );
}

export function ReportForm({ token, type, id }: { token: string; type: string; id: number }) {
  const [sent, setSent] = useState(false);
  const { busy, error, send } = useSend(token, () => setSent(true));

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    await send("/reports", { target_type: type, target_id: id, reason: form.get("reason"), note: form.get("note") || null });
  }

  return (
    <details>
      <summary>Laporkan</summary>
      {sent ? (
        <p role="status">Laporan terkirim.</p>
      ) : (
        <form onSubmit={submit} className={styles.form}>
          <label>
            Alasan
            <select name="reason">
              {REPORT_REASONS.map((r) => (
                <option key={r} value={r}>
                  {label(r)}
                </option>
              ))}
            </select>
          </label>
          <label>
            Catatan
            <input name="note" maxLength={500} />
          </label>
          {error && <p role="alert">{error}</p>}
          <button type="submit" disabled={busy}>
            Kirim laporan
          </button>
        </form>
      )}
    </details>
  );
}

export function BlockButton({ token, member, changed }: { token: string; member: number; changed: () => void }) {
  const { busy, error, send } = useSend(token, changed);

  return (
    <>
      <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`/me/blocks/${member}`, undefined, "PUT")}>
        Blokir penulis
      </button>
      {error && <p role="alert">{error}</p>}
    </>
  );
}
