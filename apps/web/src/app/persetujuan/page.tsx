import type { Metadata } from "next";
import { Approvals } from "./approvals";

export const metadata: Metadata = { title: "Persetujuan pengeluaran" };

export default function Page() {
  return <Approvals />;
}
