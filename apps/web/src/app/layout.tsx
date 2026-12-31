import type { Metadata } from "next";
import localFont from "next/font/local";
import { Suspense } from "react";
import { Foot } from "./foot";
import { Nav } from "./nav";
import "./globals.css";

const jakarta = localFont({
  src: [
    { path: "./fonts/plus-jakarta-sans-latin-400-normal.woff2", weight: "400" },
    { path: "./fonts/plus-jakarta-sans-latin-500-normal.woff2", weight: "500" },
    { path: "./fonts/plus-jakarta-sans-latin-600-normal.woff2", weight: "600" },
    { path: "./fonts/plus-jakarta-sans-latin-700-normal.woff2", weight: "700" },
    { path: "./fonts/plus-jakarta-sans-latin-800-normal.woff2", weight: "800" },
  ],
  display: "swap",
});

export const metadata: Metadata = {
  title: "Nouvo Indonesia",
  description: "Portal Nouvo Indonesia",
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="id" className={jakarta.className}>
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
