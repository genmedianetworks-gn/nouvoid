"use client";

import { useState } from "react";
import { api, type Organization, type Page } from "@/lib/api";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Shell } from "../registrasi/shell";

type Member = { full_name: string; member_number: string; city: string | null; joined_at: string; status: string };

export function Members() {
  return <Shell title="Daftar anggota">{(token) => <Directory token={token} />}</Shell>;
}

function Directory({ token }: { token: string }) {
  const [selected, setSelected] = useState<number | null>(null);
  const [page, setPage] = useState(1);
  const organizations = useLoad("organizations", () => api<Page<Organization>>("/organizations?per_page=100"));

  return (
    <Card title="Anggota per organisasi">
      <Loaded {...organizations}>
        {({ data }) => (
          <label className={styles.form}>
            Organisasi
            <select
              value={selected ?? ""}
              onChange={(e) => {
                setSelected(Number(e.target.value) || null);
                setPage(1);
              }}
            >
              <option value="">Pilih…</option>
              {data
                .filter((o) => o.type !== "regional")
                .map((o) => (
                  <option key={o.id} value={o.id}>
                    {o.name}
                  </option>
                ))}
            </select>
          </label>
        )}
      </Loaded>
      {selected && <List key={`${selected}-${page}`} token={token} id={selected} page={page} setPage={setPage} />}
    </Card>
  );
}

function List({ token, id, page, setPage }: { token: string; id: number; page: number; setPage: (n: number) => void }) {
  const members = useLoad(`members-${id}-${page}`, () =>
    api<Page<Member>>(`/organizations/${id}/members?page=${page}`, { token }),
  );

  return (
    <Loaded {...members}>
      {({ data, meta }) =>
        data.length === 0 ? (
          <p>Belum ada anggota.</p>
        ) : (
          <>
            <ul className={styles.list}>
              {data.map((m) => (
                <li key={m.member_number}>
                  <strong>{m.full_name}</strong>
                  <span className={styles.muted}>
                    {m.member_number} · {m.city ?? "-"} · sejak {m.joined_at} · {m.status}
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
        )
      }
    </Loaded>
  );
}
