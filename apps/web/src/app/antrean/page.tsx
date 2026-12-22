import type { Metadata } from "next";
import { Queue } from "./queue";

export const metadata: Metadata = { title: "Antrean registrasi (pembuktian)" };

export default function Page() {
  return <Queue />;
}
