"use client";

import { useEffect, useState, type FormEvent, type ReactNode } from "react";
import {
  api,
  ApiError,
  type Me,
  type Motorcycle,
  type Organization,
  type Page,
  type Profile,
} from "@/lib/api";
import { setToken, useToken } from "./session";
import { AccountSecurity } from "./security";
import { useLoad, type Load } from "./use-load";
import styles from "./proof.module.css";

export function Proof() {
  const token = useToken();
  const [notice, setNotice] = useState<string | null>(null);

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Pembuktian Stage 1A</h1>
      {token ? (
        <Account
          key={token}
          token={token}
          onExpired={() => {
            setNotice("Sesi berakhir. Silakan masuk lagi.");
            setToken(null);
          }}
        />
      ) : (
        <Card title="Status login">
          <p>Belum masuk.</p>
          {notice && <p role="status">{notice}</p>}
          <LoginForm onDone={() => setNotice(null)} />
        </Card>
      )}
      <Organizations />
    </main>
  );
}

export function Card({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className={styles.card} aria-live="polite">
      <h2>{title}</h2>
      {children}
    </section>
  );
}

export function Loaded<T>({
  state,
  retry,
  children,
}: {
  state: Load<T>;
  retry: () => void;
  children: (data: T) => ReactNode;
}) {
  if (state.kind === "loading") return <p className={styles.muted}>Memuat…</p>;
  if (state.kind === "error") {
    return (
      <>
        <p role="alert">{state.error.message}</p>
        <button type="button" className={styles.secondary} onClick={retry}>
          Coba lagi
        </button>
      </>
    );
  }
  return <>{children(state.data)}</>;
}

export function LoginForm({ onDone }: { onDone: () => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setBusy(true);
    setError(null);
    try {
      const { data } = await api<{ data: { token: string } }>("/auth/login", {
        method: "POST",
        body: { email: form.get("email"), password: form.get("password"), device_name: "web" },
      });
      onDone();
      setToken(data.token);
    } catch (e) {
      setError((e as ApiError).message);
      setBusy(false);
    }
  }

  return (
    <form onSubmit={submit} className={styles.form}>
      <label>
        Email
        <input name="email" type="email" autoComplete="username" required />
      </label>
      <label>
        Password
        <input name="password" type="password" autoComplete="current-password" required />
      </label>
      {error && <p role="alert">{error}</p>}
      <button type="submit" disabled={busy}>
        {busy ? "Memproses…" : "Masuk"}
      </button>
    </form>
  );
}

function Account({ token, onExpired }: { token: string; onExpired: () => void }) {
  const me = useLoad("me", () => api<{ data: Me }>("/me", { token }));
  const expired = me.state.kind === "error" && me.state.error.code === "unauthenticated";

  useEffect(() => {
    if (expired) onExpired();
  }, [expired, onExpired]);

  async function logout() {
    // Token lokal tetap dibuang walau server tidak terjangkau.
    await api("/auth/logout", { method: "POST", token }).catch(() => {});
    setToken(null);
  }

  return (
    <>
      <Card title="Status login">
        <Loaded {...me}>
          {({ data }) => (
            <p>
              Masuk sebagai <strong>{data.name}</strong> ({data.email})
            </p>
          )}
        </Loaded>
        <button type="button" className={styles.secondary} onClick={logout}>
          Keluar
        </button>
      </Card>
      <AccountSecurity token={token} />
      <Card title="Profil saya">
        <Loaded {...me}>
          {({ data }) =>
            data.member ? (
              <MemberDetail token={token} />
            ) : (
              <p>Akun ini belum menjadi anggota.</p>
            )
          }
        </Loaded>
      </Card>
    </>
  );
}

function MemberDetail({ token }: { token: string }) {
  const profile = useLoad("profile", () => api<{ data: Profile }>("/me/profile", { token }));
  const motorcycles = useLoad("motorcycles", () =>
    api<{ data: Motorcycle[] }>("/me/motorcycles", { token }),
  );

  return (
    <>
      <Loaded {...profile}>
        {({ data }) => (
          <dl className={styles.facts}>
            <dt>Nama</dt>
            <dd>{data.full_name}</dd>
            <dt>Nomor anggota</dt>
            <dd>{data.member_number ?? "Belum ada"}</dd>
            <dt>Jenis</dt>
            <dd>{data.type === "privater" ? "Privater" : "Anggota chapter"}</dd>
            <dt>Status</dt>
            <dd>{data.status}</dd>
            <dt>Organisasi</dt>
            <dd>
              {data.membership
                ? `${data.membership.organization.name} (${data.membership.organization.status})`
                : "Belum tercatat"}
            </dd>
          </dl>
        )}
      </Loaded>
      <h3>Motor saya</h3>
      <Loaded {...motorcycles}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Belum ada motor.</p>
          ) : (
            <ul className={styles.list}>
              {data.map((m) => (
                <li key={m.id}>
                  {m.variant} ({m.year}){m.color ? `, ${m.color}` : ""}
                </li>
              ))}
            </ul>
          )
        }
      </Loaded>
    </>
  );
}

function Organizations() {
  const [page, setPage] = useState(1);
  const organizations = useLoad(`organizations-${page}`, () =>
    api<Page<Organization>>(`/organizations?page=${page}`),
  );

  return (
    <Card title="Daftar organisasi">
      <Loaded {...organizations}>
        {({ data, meta }) =>
          data.length === 0 ? (
            <p>Belum ada organisasi.</p>
          ) : (
            <>
              <ul className={styles.list}>
                {data.map((o) => (
                  <li key={o.id}>
                    <strong>{o.name}</strong>
                    <span className={styles.muted}>
                      {o.type} · {o.status}
                      {o.parent ? ` · di bawah ${o.parent.name}` : ""}
                    </span>
                  </li>
                ))}
              </ul>
              {meta.last_page > 1 && (
                <div className={styles.pager}>
                  <button type="button" disabled={page === 1} onClick={() => setPage(page - 1)}>
                    Sebelumnya
                  </button>
                  <button
                    type="button"
                    disabled={page === meta.last_page}
                    onClick={() => setPage(page + 1)}
                  >
                    Berikutnya
                  </button>
                </div>
              )}
            </>
          )
        }
      </Loaded>
    </Card>
  );
}
