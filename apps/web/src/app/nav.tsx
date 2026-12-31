"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useToken } from "./bukti/session";

// Alamat pertama adalah tujuan menu; sisanya halaman lain di bagian yang sama.
const ITEMS = [
  ["Threads", ["/forum"]],
  ["Marketplace", ["/listing", "/merchandise", "/mitra"]],
  ["Komunitas", ["/kepengurusan", "/dokumen", "/keputusan", "/pemilihan"]],
  ["Agenda", ["/event"]],
] as const;

// Gambar suasana di kepala halaman. Awalan yang cocok lebih dulu yang dipakai.
const SCENES = [
  ["/forum", "threads"],
  ["/listing", "marketplace"],
  ["/merchandise", "marketplace"],
  ["/pesanan", "marketplace"],
  ["/penjual", "marketplace"],
  ["/mitra", "mitra"],
  ["/paket", "mitra"],
  ["/screening", "mitra"],
  ["/event/", "event"],
  ["/event", "agenda"],
  ["/sponsor-saya", "event"],
  ["/laporan-organisasi", "kas"],
  ["/buku-kas", "kas"],
  ["/iuran", "kas"],
  ["/pembayaran", "kas"],
  ["/pengeluaran", "kas"],
  ["/persetujuan", "rapat"],
  ["/pemilihan", "rapat"],
  ["/keputusan", "rapat"],
  ["/moderasi", "rapat"],
  ["/laporan", "rapat"],
] as const;

export function Nav() {
  const path = usePathname();
  const token = useToken();
  const scene = path === "/" ? "beranda" : (SCENES.find(([prefix]) => path.startsWith(prefix))?.[1] ?? "komunitas");
  const menu = ITEMS.map(([label, paths]) => (
    <Link key={label} href={paths[0]} aria-current={paths.some((p) => path.startsWith(p)) ? "page" : undefined}>
      {label}
    </Link>
  ));

  return (
    <>
      <div className="scene" data-scene={scene} aria-hidden="true">
        <div style={{ backgroundImage: `url(/scene/${scene}.svg)` }} />
      </div>
      <nav className="nav" aria-label="Menu utama">
        <Link href="/" className="nav-brand" aria-current={path === "/" ? "page" : undefined}>
          Nouvo Indonesia
        </Link>
        <div className="nav-menu">{menu}</div>
        <Link href="/akun" className="nav-account" aria-current={path.startsWith("/akun") ? "page" : undefined}>
          {token ? "Akun" : "Masuk"}
        </Link>
        {/* `key` menutup menu kembali sesudah pindah halaman. */}
        <details key={path} className="nav-more">
          <summary aria-label="Buka menu">
            <svg width="22" height="22" viewBox="0 0 22 22" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" aria-hidden="true">
              <path d="M3 7h16M3 15h16" />
            </svg>
          </summary>
          <div>{menu}</div>
        </details>
      </nav>
    </>
  );
}
