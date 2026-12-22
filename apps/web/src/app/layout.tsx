import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "Yamaha Nouvo Indonesia",
  description: "Portal Yamaha Nouvo Indonesia",
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="id">
      <body>{children}</body>
    </html>
  );
}
