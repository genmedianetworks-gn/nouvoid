"use client";

import Link from "next/link";
import { api, type Page } from "@/lib/api";
import { wibParts, type EventSummary } from "@/lib/events";
import { Card, Loaded } from "./bukti/proof";
import { useToken } from "./bukti/session";
import { useLoad } from "./bukti/use-load";
import styles from "./bukti/proof.module.css";
import home from "./home.module.css";

type Menu = readonly (readonly [string, string])[];

const PUBLIC: Menu = [
  ["/forum", "Threads"],
  ["/listing", "Marketplace"],
  ["/merchandise", "Merchandise"],
  ["/mitra", "Mitra"],
  ["/kepengurusan", "Komunitas"],
  ["/event", "Agenda"],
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
      <header className={home.hero}>
        <h1>
          Jumat malam,
          <br />
          ketemu di parkiran.
        </h1>
        <p>Tempat ngumpul, tanya bengkel, dan jual beli part sesama pemilik motor yang sama.</p>
        <Link href="/event" className={home.cta}>
          Cari kopdar terdekat
        </Link>
      </header>
      <Upcoming />
      {token ? (
        <>
          <Links title="Saya" items={MINE} />
          <Officer key={token} token={token} />
        </>
      ) : (
        <Card title="Gabung">
          <p>Masuk atau buat akun untuk mendaftar anggota, membayar iuran, dan ikut ngobrol di Threads.</p>
          <p>
            <Link href="/akun">Masuk</Link> · <Link href="/daftar">Buat akun</Link>
          </p>
        </Card>
      )}
      <Links title="Jelajahi" items={PUBLIC} />
    </main>
  );
}

/** Tiga event terdekat. Kalau gagal dimuat, sisa beranda tetap bisa dipakai. */
function Upcoming() {
  const events = useLoad("home-events", () => api<Page<EventSummary>>("/events?when=akan_datang"));
  const rows = events.state.kind === "done" ? events.state.data.data.slice(0, 3) : [];

  return (
    <section className={home.days} aria-label="Kopdar terdekat" aria-busy={events.state.kind === "loading"}>
      {rows.map((event) => {
        const at = wibParts(event.starts_at);

        return (
          <Link key={event.id} href={`/event/${event.id}`} className={home.day}>
            <span>
              {at.weekday}, {at.month}
            </span>
            <b>{at.day}</b>
            <h2>{event.title}</h2>
            <p>
              {at.time} di {event.location}
            </p>
          </Link>
        );
      })}
      {rows.length === 0 && (
        <Link href="/event" className={home.day}>
          <h2>{events.state.kind === "loading" ? "Memuat jadwal kopdar…" : "Belum ada jadwal kopdar yang tampil"}</h2>
          <p>Buka Agenda untuk melihat semua event.</p>
        </Link>
      )}
    </section>
  );
}

function Officer({ token }: { token: string }) {
  const grants = useLoad("home-permissions", () => api<{ data: unknown[] }>("/me/permissions", { token }));

  return (
    <Loaded {...grants}>{({ data }) => (data.length > 0 ? <Links title="Pengurus" items={OFFICER} /> : null)}</Loaded>
  );
}
