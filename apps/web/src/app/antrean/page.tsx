import type { Metadata } from "next";
import { Queue } from "./queue";

export const metadata: Metadata = { title: "Antrean registrasi" };

export default function Page() {
  return <Queue />;
}
