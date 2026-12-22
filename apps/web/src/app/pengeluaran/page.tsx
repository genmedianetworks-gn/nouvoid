import type { Metadata } from "next";
import { Expenses } from "./expenses";

export const metadata: Metadata = { title: "Pengajuan pengeluaran" };

export default function Page() {
  return <Expenses />;
}
