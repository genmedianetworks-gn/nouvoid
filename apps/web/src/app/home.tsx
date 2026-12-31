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
    <main className={styles.page}>
      <h1 className={styles.title}>Kopdar terdekat</h1>
      <div className={home.board}>
        <div>
          <Upcoming />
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
    </main>
  );
}

/** Tiga event terdekat. Kalau gagal dimuat, sisa beranda tetap bisa dipakai. */
function Upcoming() {
  const events = useLoad("home-events", () => api<Page<EventSummary>>("/events?when=akan_datang"));

  return (
    <Loaded {...events}>
      {({ data }) => {
        const [first, ...rest] = data.slice(0, 3);
        if (!first) {
          return (
            <p className={home.empty}>
              Belum ada jadwal kopdar. <Link href="/event">Buka Agenda</Link>
            </p>
          );
        }
        const at = wibParts(first.starts_at);

        return (
          <>
            <Link href={`/event/${first.id}`} className={home.next}>
              <b>{at.day}</b>
              <span>
                {at.weekday}, {at.month} · {at.time}
              </span>
              <strong>{first.title}</strong>
              <span>{first.location}</span>
              <em>Lihat detail kopdar</em>
            </Link>
            {rest.length > 0 && (
              <Card title="Sesudahnya">
                <Events rows={rest} />
              </Card>
            )}
          </>
        );
      }}
    </Loaded>
  );
}

function Officer({ token }: { token: string }) {
  const grants = useLoad("home-permissions", () => api<{ data: unknown[] }>("/me/permissions", { token }));

  return (
    <Loaded {...grants}>{({ data }) => (data.length > 0 ? <Links title="Pengurus" items={OFFICER} /> : null)}</Loaded>
  );
}
