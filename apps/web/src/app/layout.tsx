import type { Metadata, Viewport } from "next";
import { Albert_Sans } from "next/font/google";
import { Suspense } from "react";
import { Foot } from "./foot";
import { Nav } from "./nav";
import "./globals.css";
import "./photos.css";

const body = Albert_Sans({ subsets: ["latin"], display: "swap" });
const display = Albert_Sans({ subsets: ["latin"], variable: "--font-display", display: "swap" });

export const metadata: Metadata = {
  title: "Nouvo Indonesia",
  description: "Portal Nouvo Indonesia",
};

export const viewport: Viewport = { viewportFit: "cover", themeColor: "#4f1b39" };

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
