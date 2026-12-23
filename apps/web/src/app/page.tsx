import Link from "next/link";
import { ApiStatus } from "./api-status";

export default function Page() {
  return (
    <main style={{ maxWidth: 480, margin: "0 auto", padding: 24 }}>
      <h1 style={{ fontSize: 20, marginBottom: 16 }}>Status sistem</h1>
      <ApiStatus />
      <p style={{ marginTop: 16 }}>
        <Link href="/kepengurusan">Kepengurusan</Link> · <Link href="/dokumen">Dokumen</Link> · <Link href="/keputusan">Keputusan</Link> · <Link href="/pemilihan">Pemilihan</Link> ·{" "}
        <Link href="/buku-kas">Buku kas</Link> · <Link href="/pengeluaran">Pengajuan</Link> ·{" "}
        <Link href="/persetujuan">Persetujuan</Link> · <Link href="/registrasi">Registrasi</Link> ·{" "}
        <Link href="/antrean">Antrean</Link> · <Link href="/anggota">Anggota</Link> ·{" "}
        <Link href="/iuran">Iuran</Link> ·{" "}
        <Link href="/forum">Forum</Link> · <Link href="/listing">Jual-beli</Link> · <Link href="/moderasi">Moderasi</Link> ·{" "}
        <Link href="/paket">Paket mitra</Link> · <Link href="/mitra">Mitra</Link> · <Link href="/mitra-saya">Mitra saya</Link> ·{" "}
        <Link href="/screening">Screening</Link> · <Link href="/event">Event</Link> · <Link href="/merchandise">Merchandise</Link> ·{" "}
        <Link href="/pesanan">Pesanan</Link> · <Link href="/penjual">Penjual</Link> ·{" "}
        <Link href="/laporan-organisasi">Laporan organisasi</Link> · <Link href="/daftar">Daftar akun</Link> · <Link href="/akun/hapus">Hapus akun</Link>
      </p>
    </main>
  );
}
