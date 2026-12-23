"use client";

import Link from "next/link";
import { api } from "@/lib/api";
import { Card, Loaded } from "./bukti/proof";
import { useToken } from "./bukti/session";
import { useLoad } from "./bukti/use-load";
import styles from "./bukti/proof.module.css";

type Menu = readonly (readonly [string, string])[];

const PUBLIC: Menu = [
  ["/event", "Event"],
  ["/merchandise", "Merchandise"],
  ["/listing", "Jual beli"],
  ["/mitra", "Mitra"],
  ["/forum", "Forum"],
  ["/laporan-organisasi", "Laporan organisasi"],
  ["/kepengurusan", "Kepengurusan"],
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
      <h1 className={styles.title}>Nouvo Indonesia</h1>
      {token ? (
        <>
          <Links title="Saya" items={MINE} />
          <Officer key={token} token={token} />
        </>
      ) : (
        <Card title="Gabung">
          <p>Masuk atau buat akun untuk mendaftar anggota, membayar iuran, dan ikut forum.</p>
          <p>
            <Link href="/akun">Masuk</Link> · <Link href="/daftar">Buat akun</Link>
          </p>
        </Card>
      )}
      <Links title="Jelajahi" items={PUBLIC} />
    </main>
  );
}

function Officer({ token }: { token: string }) {
  const grants = useLoad("home-permissions", () => api<{ data: unknown[] }>("/me/permissions", { token }));

  return (
    <Loaded {...grants}>{({ data }) => (data.length > 0 ? <Links title="Pengurus" items={OFFICER} /> : null)}</Loaded>
  );
}
