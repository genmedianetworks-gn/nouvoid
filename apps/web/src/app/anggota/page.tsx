import type { Metadata } from "next";
import { Members } from "./members";

export const metadata: Metadata = { title: "Daftar anggota" };

export default function Page() {
  return <Members />;
}
