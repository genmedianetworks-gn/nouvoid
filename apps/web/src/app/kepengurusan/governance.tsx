"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { api, type Organization, type Page } from "@/lib/api";
import { PERMISSION_LABELS, SCOPE_LABELS, type Board, type Grant } from "@/lib/governance";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { setToken, useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import screen from "../screens.module.css";
import { Avatar } from "../avatar";
import { Events } from "../event/list";
import type { EventSummary } from "@/lib/events";
import { Manage } from "./manage";
import { HeadClaims } from "./head-claims";

export function Governance() {
  const token = useToken();

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Komunitas</h1>
      <p className={styles.subnav}>
        <Link href="/dokumen">Dokumen organisasi</Link>  <Link href="/keputusan">Keputusan dan banding</Link> 
        <Link href="/pemilihan">Pemilihan</Link>
      </p>
      {token ? (
        <SignedIn key={token} token={token} />
      ) : (
        <Card title="Status login">
          <p>Masuk untuk melihat kepengurusan.</p>
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

function SignedIn({ token }: { token: string }) {
  const grants = useLoad("permissions", () => api<{ data: Grant[] }>("/me/permissions", { token }));
  const expired = grants.state.kind === "error" && grants.state.error.code === "unauthenticated";

  useEffect(() => {
    if (expired) setToken(null);
  }, [expired]);

  return (
    <>
      <Card title="Izin saya">
        <Loaded {...grants}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Akun ini tidak memegang jabatan dengan izin kelola.</p>
            ) : (
              data.map((grant, index) => (
                <div key={index}>
                  <strong>
                    {grant.position} · {grant.organization.name}
                  </strong>
                  <p className={styles.muted}>{grant.term ? `Sampai ${grant.term.ends_on}` : "Sampai pengurus baru disahkan"}</p>
                  <ul className={styles.list}>
                    {grant.permissions.map((p) => (
                      <li key={`${p.code}-${p.scope}`}>
                        {PERMISSION_LABELS[p.code] ?? p.code}
                        <span className={styles.muted}>{SCOPE_LABELS[p.scope]}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              ))
            )
          }
        </Loaded>
      </Card>
      <Boards token={token} />
      <HeadClaims token={token} />
    </>
  );
}

function Boards({ token }: { token: string }) {
  const [selected, setSelected] = useState<number | null>(null);
  // 100 cukup untuk halaman pembuktian; web produksi butuh pencarian.
  const organizations = useLoad("board-organizations", () =>
    api<Page<Organization>>("/organizations?per_page=100"),
  );

  return (
    <Card title="Kepengurusan">
      <Loaded {...organizations}>
        {({ data }) => {
          const id = selected ?? data[0]?.id;
          if (!id) return <p>Belum ada organisasi.</p>;

          return (
            <>
              <label className={styles.form}>
                Organisasi
                <select value={id} onChange={(e) => setSelected(Number(e.target.value))}>
                  {data.map((o) => (
                    <option key={o.id} value={o.id}>
                      {o.name}
                    </option>
                  ))}
                </select>
              </label>
              <Club key={`club-${id}`} id={id} name={data.find((o) => o.id === id)!.name} />
              <BoardDetail key={id} token={token} organization={id} />
              <Manage key={`manage-${id}`} token={token} organization={data.find((o) => o.id === id)!} />
            </>
          );
        }}
      </Loaded>
    </Card>
  );
}

function Club({ id, name }: { id: number; name: string }) {
  const events = useLoad("club-events", () => api<Page<EventSummary>>("/events?when=akan_datang"));
  const mine = events.state.kind === "done" ? events.state.data.data.filter((e) => e.organization.id === id) : [];

  return (
    <>
      <div className={screen.cover} />
      <header className={screen.profile}>
        <h2>{name}</h2>
        <nav className={screen.actions} aria-label={`Halaman ${name}`}>
          <Link href="/dokumen">Dokumen</Link>
          <Link href="/keputusan">Keputusan</Link>
          <Link href="/pemilihan">Pemilihan</Link>
        </nav>
      </header>
      <h3>Yang akan datang</h3>
      {mine.length === 0 ? <p className={styles.muted}>Belum ada jadwal.</p> : <Events rows={mine} />}
    </>
  );
}

function BoardDetail({ token, organization }: { token: string; organization: number }) {
  const board = useLoad(`board-${organization}`, () =>
    api<{ data: Board }>(`/organizations/${organization}/board`, { token }),
  );

  return (
    <Loaded {...board}>
      {({ data }) => (
        <>
          <h3>Periode aktif</h3>
          {data.term ? (
            <p>
              {data.term.name}
              <span className={styles.muted}>
                {" "}
                ({data.term.starts_on} sampai {data.term.ends_on})
              </span>
            </p>
          ) : (
            <p>Belum ada periode aktif.</p>
          )}
          <h3>Pengurus aktif</h3>
          {data.assignments.length === 0 ? (
            <p>Belum ada pengurus.</p>
          ) : (
            <ul className={screen.rows}>
              {data.assignments.map((a) => (
                <li key={a.id} className={screen.row}>
                  <Avatar name={a.member_name} />
                  <div>
                  <strong>{a.member_name}</strong>
                  <small>
                    {a.position}
                    {a.unit ? ` · ${a.unit}` : ""}
                    {a.supervisory ? " · badan pengawas" : ""}
                  </small>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </Loaded>
  );
}
