import type { Metadata } from "next";
import { Elections } from "./list";

export const metadata: Metadata = { title: "Pemilihan pengurus" };

export default function Page() {
  return <Elections />;
}
