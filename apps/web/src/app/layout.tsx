import type { Metadata, Viewport } from "next";
import { Barlow, Barlow_Semi_Condensed } from "next/font/google";
import { Suspense } from "react";
import { Foot } from "./foot";
import { Nav } from "./nav";
import "./globals.css";
import "./photos.css";

const body = Barlow({ subsets: ["latin"], weight: ["400", "500", "600", "700"], display: "swap" });
const display = Barlow_Semi_Condensed({ subsets: ["latin"], weight: ["600", "700"], variable: "--font-display", display: "swap" });

export const metadata: Metadata = {
  title: "Nouvo Indonesia",
  description: "Portal Nouvo Indonesia",
};

export const viewport: Viewport = { viewportFit: "cover", themeColor: "#17191c" };

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="id" className={`${body.className} ${display.variable}`}>
      <body>
        {/* usePathname butuh batas Suspense pada halaman dengan alamat dinamis. */}
        <Suspense fallback={<div className="nav" />}>
          <Nav />
        </Suspense>
        {children}
        <Foot />
      </body>
    </html>
  );
}
