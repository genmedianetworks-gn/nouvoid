import type { Metadata } from "next";
import { Governance } from "./governance";

export const metadata: Metadata = { title: "Pembuktian Stage 6A" };

export default function Page() {
  return <Governance />;
}
