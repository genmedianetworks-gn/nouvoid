import type { Metadata } from "next";
import { Documents } from "./documents";

export const metadata: Metadata = { title: "Dokumen organisasi" };

export default function Page() {
  return <Documents />;
}
