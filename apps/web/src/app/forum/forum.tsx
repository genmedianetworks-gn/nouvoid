"use client";

import { useState, type FormEvent } from "react";
import { api, type Page } from "@/lib/api";
import { uploadPhotos, type Category, type ThreadSummary } from "@/lib/community";
import { newKey } from "@/lib/registration";
import { Card, LoginForm, Loaded } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import screen from "../screens.module.css";
import { Avatar } from "../avatar";
import { Links, RulesCard, useSend } from "../komunitas/parts";

export function Forum() {
  const token = useToken();

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Threads</h1>
      <Links />
      {token ? (
        <>
          <Member key={token} token={token} />
        </>
      ) : (
        <>
          <PublicForum />
          <Card title="Masuk sebagai anggota">
            <LoginForm onDone={() => {}} />
          </Card>
        </>
      )}
    </main>
  );
}

function Member({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const [selected, setSelected] = useState<Category | null>(null);
  const changed = () => setVersion((n) => n + 1);
  const categories = useLoad("categories", () => api<{ data: Category[] }>("/forum/categories", { token }));

  return (
    <>
      <RulesCard token={token} version={version} changed={changed} />
      <Card title="Kategori">
        <Loaded {...categories}>
          {({ data }) => (
            <div className={screen.cats}>
              {data.map((c, i) => (
                <button key={c.id} type="button" title={`${c.organization.name}, ${c.visibility}`} className={styles.secondary} aria-pressed={selected?.id === c.id} onClick={() => setSelected(c)}>
                  <i className={screen[`c${i % 4}`]} aria-hidden="true" />
                  {c.name}
                </button>
              ))}
            </div>
          )}
        </Loaded>
      </Card>
      {selected && <Threads key={selected.id} token={token} category={selected} version={version} changed={changed} />}
    </>
  );
}

function Threads({ token, category, version, changed }: { token: string; category: Category; version: number; changed: () => void }) {
  const [page, setPage] = useState(1);
  const [key, setKey] = useState(newKey);
  const threads = useLoad(`threads-${category.id}-${version}-${page}`, () =>
    api<Page<ThreadSummary>>(`/forum/categories/${category.id}/threads?page=${page}`, { token }),
  );
  const { busy, error, run } = useSend(token, changed);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const element = event.currentTarget;
    const form = new FormData(element);
    const files = form.getAll("photos").filter((f): f is File => f instanceof File && f.size > 0);
    const done = await run(async () => {
      const media_ids = await uploadPhotos(token, files);
      await api(`/forum/categories/${category.id}/threads`, {
        method: "POST",
        token,
        idempotencyKey: key,
        body: { title: form.get("title"), body: form.get("body"), media_ids },
      });
    });
    if (done) {
      element.reset();
      setKey(newKey());
    }
  }

  return (
    <Card title={category.name}>
      <Loaded {...threads}>
        {({ data, meta }) => (
          <>
            {data.length === 0 && <p>Belum ada thread.</p>}
            <ul className={screen.rows}>
              {data.map((t) => (
                <li key={t.id} className={screen.row}>
                  {t.cover ? (
                    // eslint-disable-next-line @next/next/no-img-element -- URL bertanda tangan dari API
                    <img className={screen.thumb} src={t.cover} alt="" />
                  ) : (
                    <span className={screen.thumb} />
                  )}
                  <Avatar name={t.author.name} />
                  <div>
                    <a href={`/forum/${t.id}`}>{t.title}</a>
                    <small>
                      {t.author.name}
                      {t.status === "dikunci" ? ", dikunci" : ""}
                    </small>
                  </div>
                  <span className={screen.count}>
                    <b>{t.replies_count}</b>balasan
                  </span>
                </li>
              ))}
            </ul>
            {meta.last_page > 1 && (
              <div className={styles.pager}>
                <button type="button" disabled={page === 1} onClick={() => setPage(page - 1)}>
                  Sebelumnya
                </button>
                <button type="button" disabled={page === meta.last_page} onClick={() => setPage(page + 1)}>
                  Berikutnya
                </button>
              </div>
            )}
          </>
        )}
      </Loaded>
      {category.can_post ? (
        <form onSubmit={submit} className={styles.form}>
          <h3>Thread baru</h3>
          {category.visibility === "publik" && <p>Tulisan ini bisa dibaca siapa saja.</p>}
          <label>
            Judul
            <input name="title" maxLength={150} required />
          </label>
          <label>
            Isi
            <textarea name="body" maxLength={10000} rows={4} required />
          </label>
          <label>
            Foto (maksimal 5)
            <input name="photos" type="file" accept="image/jpeg,image/png,image/webp" multiple />
          </label>
          {error && <p role="alert">{error}</p>}
          <button type="submit" disabled={busy}>
            {busy ? "Mengirim…" : "Kirim"}
          </button>
        </form>
      ) : (
        <p className={styles.muted}>Anda hanya bisa membaca kategori ini.</p>
      )}
    </Card>
  );
}

/** Tanpa masuk: hanya kategori publik. */
function PublicForum() {
  const [selected, setSelected] = useState<number | null>(null);
  const categories = useLoad("public-categories", () => api<{ data: { id: number; name: string }[] }>("/public/forum/categories"));

  return (
    <Card title="Kategori publik">
      <Loaded {...categories}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Belum ada kategori publik.</p>
          ) : (
            <ul className={styles.list}>
              {data.map((c) => (
                <li key={c.id}>
                  <button type="button" className={styles.secondary} onClick={() => setSelected(c.id)}>
                    {c.name}
                  </button>
                </li>
              ))}
            </ul>
          )
        }
      </Loaded>
      {selected && <PublicThreads key={selected} category={selected} />}
    </Card>
  );
}

function PublicThreads({ category }: { category: number }) {
  const threads = useLoad(`public-${category}`, () =>
    api<Page<{ id: number; title: string; author: { name: string } }>>(`/public/forum/categories/${category}/threads`),
  );

  return (
    <Loaded {...threads}>
      {({ data }) => (
        <ul className={screen.rows}>
          {data.length === 0 && <li>Belum ada thread.</li>}
          {data.map((t) => (
            <li key={t.id} className={screen.row}>
              <span className={screen.thumb} />
              <Avatar name={t.author.name} />
              <div>
                <a href={`/forum/${t.id}`}>{t.title}</a>
                <small>{t.author.name}</small>
              </div>
            </li>
          ))}
        </ul>
      )}
    </Loaded>
  );
}
