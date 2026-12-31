"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect } from "react";
import { useToken } from "./bukti/session";

// Alamat pertama adalah tujuan menu; sisanya halaman lain di bagian yang sama.
const ITEMS = [
  ["Threads", ["/forum"], "M21 12a8 8 0 0 1-11.6 7.1L3 21l1.9-6.4A8 8 0 1 1 21 12z"],
  ["Marketplace", ["/listing", "/merchandise", "/mitra"], "M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4zM3 6h18M16 10a4 4 0 0 1-8 0"],
  ["Komunitas", ["/kepengurusan", "/dokumen", "/keputusan", "/pemilihan"], "M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM2 21a7 7 0 0 1 14 0M16 3.5a4 4 0 0 1 0 7.5M22 21a7 7 0 0 0-4-6.3"],
  ["Agenda", ["/event"], "M4 5h16v16H4zM4 10h16M8 3v4M16 3v4"],
] as const;

const HOME = ["Beranda", ["/"], "M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z"] as const;

// Kelompok foto contoh per bagian (photos.css).
const TOPICS = {
  pasar: ["/listing", "/merchandise", "/mitra", "/toko", "/paket", "/penjual", "/pesanan", "/sponsor-saya"],
  komunitas: ["/forum", "/komunitas", "/kepengurusan", "/pemilihan", "/keputusan"],
  berkas: ["/dokumen", "/kas", "/buku-kas", "/pengeluaran", "/iuran", "/pembayaran", "/laporan", "/persetujuan"],
  akun: ["/akun", "/daftar", "/lupa-password", "/registrasi", "/anggota", "/antrean", "/screening", "/moderasi"],
};

export function Nav() {
  const path = usePathname();
  const token = useToken();
  const current = (paths: readonly string[]) =>
    paths.some((p) => (p === "/" ? path === "/" : path.startsWith(p))) ? "page" : undefined;

  useEffect(() => {
    const found = Object.entries(TOPICS).find(([, paths]) => paths.some((p) => path.startsWith(p)));
    document.documentElement.dataset.topic = found?.[0] ?? "umum";
  }, [path]);

  return (
    <>
      <header className="nav">
        <div>
          <Link href="/" className="nav-brand">
            Nouvo Indonesia
          </Link>
          <nav className="nav-menu" aria-label="Menu utama">
            {ITEMS.map(([label, paths]) => (
              <Link key={label} href={paths[0]} aria-current={current(paths)}>
                {label}
              </Link>
            ))}
          </nav>
          <Link href="/akun" className="nav-account" aria-current={current(["/akun"])}>
            {token ? "Akun" : "Masuk"}
          </Link>
        </div>
      </header>
      <nav className="tabs" aria-label="Menu bawah">
        {[HOME, ...ITEMS].map(([label, paths, icon]) => (
          <Link key={label} href={paths[0]} aria-current={current(paths)}>
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d={icon} />
            </svg>
            {label}
          </Link>
        ))}
      </nav>
    </>
  );
}
