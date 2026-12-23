import type { Metadata } from "next";
import { List } from "./list";

export const metadata: Metadata = { title: "Laporan organisasi" };

export default function Page() {
  return <List />;
}
