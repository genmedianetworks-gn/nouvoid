"use client";

import Link from "next/link";
import { useState } from "react";
import { api, type Organization, type Page } from "@/lib/api";
import { DOCUMENT_TYPES, type OrgDocument } from "@/lib/governance";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Action, OpenFile, SubmitForm } from "../kepengurusan/actions";

export function Documents() {
  const token = useToken();
  const [selected, setSelected] = useState<number | null>(null);
  const organizations = useLoad("document-organizations", () => api<Page<Organization>>("/organizations?per_page=100"));

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Dokumen organisasi</h1>
      <p className={styles.subnav}>
        <Link href="/kepengurusan">Kepengurusan</Link>  <Link href="/keputusan">Keputusan dan banding</Link>
      </p>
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
                    <option key={o.id} value={o.id}>{o.name}</option>
                  ))}
                </select>
              </label>
              <List key={`${id}-${token}`} token={token} organization={id} />
            </>
          );
        }}
      </Loaded>
      {!token && (
        <Card title="Masuk untuk dokumen anggota dan pengurus">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

function List({ token, organization }: { token: string | null; organization: number }) {
  const list = useLoad(`documents-${organization}-${token}`, () =>
    api<{ data: OrgDocument[]; meta: { can_manage: boolean } }>(
      token ? `/organizations/${organization}/documents` : `/public/documents?organization_id=${organization}`,
      { token },
    ),
  );

  return (
    <Card title="Dokumen">
      <Loaded {...list}>
        {({ data, meta }) => (
          <>
            {data.length === 0 ? (
              <p>Belum ada dokumen yang bisa Anda lihat.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((d) => (
                  <li key={d.id}>
                    <strong>
                      {DOCUMENT_TYPES[d.type]} · {d.title} (versi {d.version})
                    </strong>
                    <span className={styles.muted}>
                      {d.status} · {d.visibility} · terbit {d.issued_on}
                      {d.valid_until ? ` · berlaku s.d. ${d.valid_until}` : ""}
                    </span>
                    <OpenFile label="Unduh" token={token} path={`/documents/${d.id}/url`} />
                    {token && d.can_publish && <Action label="Berlakukan" token={token} path={`/documents/${d.id}/publish`} done={list.retry} />}
                  </li>
                ))}
              </ul>
            )}
            {token && meta.can_manage && (
              <SubmitForm title="Unggah dokumen" token={token} path={`/organizations/${organization}/documents`} submit="Simpan draf" done={list.retry}>
                <label>
                  Jenis
                  <select name="type">
                    {Object.entries(DOCUMENT_TYPES).map(([value, label]) => (
                      <option key={value} value={value}>{label}</option>
                    ))}
                  </select>
                </label>
                <label>Judul<input name="title" required /></label>
                <label>Versi<input name="version" required maxLength={20} /></label>
                <label>Nomor<input name="number" /></label>
                <label>Tanggal terbit<input name="issued_on" type="date" required /></label>
                <label>Berlaku sampai<input name="valid_until" type="date" /></label>
                <label>
                  Visibilitas
                  <select name="visibility" defaultValue="pengurus">
                    <option value="publik">Publik</option>
                    <option value="anggota">Anggota</option>
                    <option value="pengurus">Pengurus</option>
                  </select>
                </label>
                <label>Berkas (PDF atau gambar, maks 10 MB)<input name="file" type="file" accept="application/pdf,image/*" required /></label>
              </SubmitForm>
            )}
          </>
        )}
      </Loaded>
    </Card>
  );
}
