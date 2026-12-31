import Link from "next/link";

const LINKS = [
  ["/laporan-organisasi", "Laporan keuangan"],
  ["/dokumen", "AD/ART dan dokumen"],
  ["/keputusan", "Keputusan"],
  ["/paket", "Jadi mitra"],
  ["/kredit-foto", "Kredit foto"],
] as const;

export function Foot() {
  return (
    <footer className="foot">
      <div>
        <p>
          <strong>Nouvo Indonesia</strong>
          Komunitas resmi terdaftar di Ikatan Motor Indonesia (IMI).
        </p>
        <nav aria-label="Tautan kaki halaman">
          {LINKS.map(([href, label]) => (
            <Link key={href} href={href}>
              {label}
            </Link>
          ))}
        </nav>
      </div>
    </footer>
  );
}
