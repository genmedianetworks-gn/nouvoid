"use client";

import Link from "next/link";
import { api, type Page } from "@/lib/api";
import { wibParts, type EventSummary } from "@/lib/events";
import { Card, Loaded } from "./bukti/proof";
import { useToken } from "./bukti/session";
import { useLoad } from "./bukti/use-load";
import { Events } from "./event/list";
import styles from "./bukti/proof.module.css";
import home from "./home.module.css";
import { Stage } from "./stage";

type Menu = readonly (readonly [string, string])[];

const PUBLIC: Menu = [
  ["/merchandise", "Merchandise"],
  ["/mitra", "Mitra"],
  ["/kepengurusan", "Kepengurusan"],
  ["/laporan-organisasi", "Laporan organisasi"],
  ["/dokumen", "Dokumen"],
  ["/keputusan", "Keputusan"],
];

const MINE: Menu = [
  ["/registrasi", "Pendaftaran keanggotaan"],
  ["/iuran", "Iuran"],
  ["/pembayaran", "Pembayaran"],
  ["/pesanan", "Pesanan saya"],
  ["/pemilihan", "Pemilihan"],
  ["/sponsor-saya", "Sponsorship saya"],
  ["/paket", "Paket mitra"],
  ["/mitra-saya", "Mitra saya"],
  ["/pengeluaran", "Pengajuan dana"],
];

// Hanya ditampilkan bila server menyatakan akun ini memegang jabatan; izin tetap diperiksa di server.
const OFFICER: Menu = [
  ["/antrean", "Antrean"],
  ["/anggota", "Anggota"],
  ["/buku-kas", "Buku kas"],
  ["/persetujuan", "Persetujuan"],
  ["/persetujuan-event", "Persetujuan event"],
  ["/screening", "Screening mitra"],
  ["/moderasi", "Moderasi"],
  ["/penjual", "Panel penjual"],
];

function Links({ title, items }: { title: string; items: Menu }) {
  return (
    <Card title={title}>
      <ul className={styles.menu}>
        {items.map(([href, label]) => (
          <li key={href}>
            <Link href={href}>{label}</Link>
          </li>
        ))}
      </ul>
    </Card>
  );
}

export function Home() {
  const token = useToken();

  return (
    <main>
      <Stage>
        <Upcoming />
      </Stage>
      <div className={styles.page}>
        <div className={home.board}>
          <div>
            <Later />
          </div>
          <div>
            {token ? (
              <>
                <Links title="Saya" items={MINE} />
                <Officer key={token} token={token} />
              </>
            ) : (
              <Card title="Gabung">
                <p>Masuk atau buat akun untuk mendaftar anggota, membayar iuran, dan ikut ngobrol di Threads.</p>
                <p className={styles.subnav}>
                  <Link href="/akun">Masuk</Link>  <Link href="/daftar">Buat akun</Link>
                </p>
              </Card>
            )}
            <Links title="Jelajahi" items={PUBLIC} />
          </div>
        </div>
      </div>
    </main>
  );
}

const upcoming = () => api<Page<EventSummary>>("/events?when=akan_datang");

/** Rincian kopdar terdekat. Kalau gagal dimuat, sisa beranda tetap bisa dipakai. */
function Upcoming() {
  const events = useLoad("home-events", upcoming);

  return (
    <Loaded {...events}>
      {({ data }) => {
        const first = data[0];
        const at = first && wibParts(first.starts_at);

        return (
          <>
            <div className={home.head}>
              <h2>Kopdar terdekat</h2>
              <Link href={first ? `/event/${first.id}` : "/event"}>{first ? "Lihat detail" : "Buka Agenda"}</Link>
            </div>
            {first && at ? (
              <>
                <strong className={home.title}>{first.title}</strong>
                <dl className={home.specs}>
                  {[
                    ["Tanggal", `${at.weekday}, ${at.day} ${at.month}`],
                    ["Jam", at.time],
                    ["Tempat", first.location],
                    ["Penyelenggara", first.organization.name],
                    ["Biaya", first.mode === "berbayar" ? "Berbayar" : "Gratis"],
                  ].map(([label, value]) => (
                    <div key={label}>
                      <dt>{label}</dt>
                      <dd>{value}</dd>
                    </div>
                  ))}
                </dl>
              </>
            ) : (
              <p>Belum ada jadwal kopdar.</p>
            )}
          </>
        );
      }}
    </Loaded>
  );
}

/** Dua event sesudah yang terdekat. */
function Later() {
  const events = useLoad("home-events-later", upcoming);

  return (
    <Loaded {...events}>
      {({ data }) =>
        data.length > 1 ? (
          <Card title="Sesudahnya">
            <Events rows={data.slice(1, 3)} />
          </Card>
        ) : null
      }
    </Loaded>
  );
}

function Officer({ token }: { token: string }) {
  const grants = useLoad("home-permissions", () => api<{ data: unknown[] }>("/me/permissions", { token }));

  return (
    <Loaded {...grants}>{({ data }) => (data.length > 0 ? <Links title="Pengurus" items={OFFICER} /> : null)}</Loaded>
  );
}
