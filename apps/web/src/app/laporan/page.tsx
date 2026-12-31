import type { Metadata } from "next";
import { MyReports } from "./reports";

export const metadata: Metadata = { title: "Laporan saya" };

export default function Page() {
  return <MyReports />;
}
