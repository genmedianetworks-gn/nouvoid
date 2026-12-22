import type { Metadata } from "next";
import { Market } from "./market";

export const metadata: Metadata = { title: "Jual-beli anggota (pembuktian)" };

export default function Page() {
  return <Market />;
}
