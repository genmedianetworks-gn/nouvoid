"use client";

import { useState, type FormEvent } from "react";
import { api, type Organization, type Page } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import {
  newKey,
  REGISTRATION_LABELS,
  type ChapterRegistration,
  type MemberRegistration,
  type RegistrationOptions,
} from "@/lib/registration";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Shell, useAction } from "./shell";

export function Registration() {
  return <Shell title="Registrasi">{(token) => <Forms token={token} />}</Shell>;
}

function Forms({ token }: { token: string }) {
  // Naik setiap ada perubahan, agar daftar pengajuan dimuat ulang.
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const options = useLoad("options", () => api<{ data: RegistrationOptions }>("/membership/registration-options"));
  const organizations = useLoad("organizations", async () => {
    const [chapters, regionals] = await Promise.all(
      ["chapter", "regional"].map((type) => api<Page<Organization>>(`/organizations?type=${type}&per_page=100`)),
    );
    return { chapters: chapters.data, regionals: regionals.data };
  });

  return (
    <>
      <Mine token={token} version={version} changed={changed} />
      <Loaded {...options}>
        {({ data: rules }) => (
          <Loaded {...organizations}>
            {({ chapters, regionals }) => (
              <>
                <MemberForm token={token} changed={changed} rules={rules} chapters={chapters} />
                <ChapterForm token={token} changed={changed} rules={rules} regionals={regionals} />
              </>
            )}
          </Loaded>
        )}
      </Loaded>
    </>
  );
}

type FormProps = { token: string; changed: () => void; rules: RegistrationOptions };

function Adart({ version }: { version: string }) {
  return (
    <label>
      <span>
        <input type="checkbox" name="adart_accepted" required /> Saya menyetujui AD/ART versi {version}
      </span>
    </label>
  );
}

function Field({ label, name, type = "text" }: { label: string; name: string; type?: string }) {
  return (
    <label>
      {label}
      <input name={name} type={type} required />
    </label>
  );
}

/** Mengirim isian; kunci baru dibuat hanya setelah berhasil. */
function useSubmit(path: string, { token, changed, rules }: FormProps) {
  const action = useAction(token, changed);
  const [key, setKey] = useState(newKey);

  async function submit(event: FormEvent<HTMLFormElement>, extra: Record<string, unknown> = {}) {
    event.preventDefault();
    const form = event.currentTarget;
    const fields = Object.fromEntries(new FormData(form));
    const body = { ...fields, ...extra, adart_version: rules.adart_version, adart_accepted: true };
    if (await action.send(path, body, key)) {
      setKey(newKey());
      form.reset();
    }
  }

  return { ...action, submit };
}

function MemberForm(props: FormProps & { chapters: Organization[] }) {
  const [type, setType] = useState("anggota_chapter");
  const { busy, error, submit } = useSubmit("/me/member-registrations", props);
  const privater = props.rules.privater;

  return (
    <Card title="Daftar sebagai anggota">
      <form
        className={styles.form}
        onSubmit={(event) => {
          const data = new FormData(event.currentTarget);
          submit(event, {
            type,
            chapter_id: type === "anggota_chapter" ? Number(data.get("chapter_id")) : undefined,
            periods: type === "privater" ? Number(data.get("periods")) : undefined,
          });
        }}
      >
        <label>
          Jenis
          <select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="anggota_chapter">Anggota chapter</option>
            <option value="privater">Privater (tanpa chapter)</option>
          </select>
        </label>
        {type === "anggota_chapter" ? (
          <label>
            Chapter tujuan
            <select name="chapter_id" required>
              {props.chapters.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
        ) : privater ? (
          <label>
            Bayar untuk ({rupiah(privater.amount)} per {privater.period_unit})
            <select name="periods">
              {privater.periods.map((n) => (
                <option key={n} value={n}>
                  {n} {privater.period_unit}
                </option>
              ))}
            </select>
          </label>
        ) : (
          <p>Tarif privater belum diatur.</p>
        )}
        <Field label="Nama lengkap" name="full_name" />
        <Field label="Kota" name="city" />
        <Adart version={props.rules.adart_version} />
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          {busy ? "Mengirim…" : "Ajukan"}
        </button>
      </form>
    </Card>
  );
}

function ChapterForm(props: FormProps & { regionals: Organization[] }) {
  const { busy, error, submit } = useSubmit("/me/chapter-registrations", props);

  return (
    <Card title="Daftarkan chapter baru">
      <p className={styles.muted}>Pendaftar menjadi calon ketua chapter.</p>
      <form
        className={styles.form}
        onSubmit={(event) => {
          const data = new FormData(event.currentTarget);
          submit(event, { regional_id: Number(data.get("regional_id")) });
        }}
      >
        <label>
          Regional
          <select name="regional_id" required>
            {props.regionals.map((r) => (
              <option key={r.id} value={r.id}>
                {r.name}
              </option>
            ))}
          </select>
        </label>
        <Field label="Nama chapter" name="name" />
        <Field label="Wilayah chapter" name="region" />
        <Field label="Nama lengkap calon ketua" name="full_name" />
        <Field label="Kota" name="city" />
        <Field label="Dasar mandat" name="mandate_basis" />
        <Field label="Akhir periode awal" name="term_ends_on" type="date" />
        <Adart version={props.rules.adart_version} />
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          {busy ? "Mengirim…" : "Ajukan chapter"}
        </button>
      </form>
    </Card>
  );
}

function Mine({ token, version, changed }: { token: string; version: number; changed: () => void }) {
  const mine = useLoad(`mine-${version}`, async () => {
    const [members, chapters] = await Promise.all([
      api<Page<MemberRegistration>>("/me/member-registrations", { token }),
      api<Page<ChapterRegistration>>("/me/chapter-registrations", { token }),
    ]);
    return { members: members.data, chapters: chapters.data };
  });
  const { busy, error, send } = useAction(token, changed);

  return (
    <Card title="Pengajuan saya">
      <Loaded {...mine}>
        {({ members, chapters }) => {
          const rows = [
            ...members.map((r) => ({
              ...r,
              path: `/member-registrations/${r.id}`,
              title: `${r.type === "privater" ? "Privater" : "Anggota"} · ${r.organization.name}`,
              number: r.member_number,
            })),
            ...chapters.map((r) => ({
              ...r,
              path: `/chapter-registrations/${r.id}`,
              title: `Chapter ${r.name}`,
              number: null,
            })),
          ];

          return rows.length === 0 ? (
            <p>Belum ada pengajuan.</p>
          ) : (
            <ul className={styles.list}>
              {rows.map((r) => (
                <li key={r.path}>
                  <strong>{r.title}</strong>
                  <span className={styles.muted}>
                    {REGISTRATION_LABELS[r.status] ?? r.status}
                    {r.number ? ` · ${r.number}` : ""}
                    {r.rejection_reason ? ` · ${r.rejection_reason}` : ""}
                  </span>
                  {r.invoice && (
                    <p>
                      {r.invoice.number} · {rupiah(r.invoice.amount)} · {r.invoice.status} ·{" "}
                      <a href="/pembayaran">Bayar atau lihat</a>
                    </p>
                  )}
                  {r.can_cancel && (
                    <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`${r.path}/cancel`)}>
                      Batalkan
                    </button>
                  )}
                </li>
              ))}
            </ul>
          );
        }}
      </Loaded>
      {error && <p role="alert">{error}</p>}
    </Card>
  );
}
