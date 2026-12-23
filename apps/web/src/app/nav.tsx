"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";

const ITEMS = [
  ["/", "Beranda"],
  ["/event", "Event"],
  ["/forum", "Forum"],
  ["/merchandise", "Belanja"],
  ["/akun", "Akun"],
] as const;

export function Nav() {
  const path = usePathname();

  return (
    <nav className="nav" aria-label="Menu utama">
      {ITEMS.map(([href, label]) => (
        <Link key={href} href={href} aria-current={(href === "/" ? path === "/" : path.startsWith(href)) ? "page" : undefined}>
          {label}
        </Link>
      ))}
    </nav>
  );
}
