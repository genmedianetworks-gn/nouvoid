import type { Metadata } from "next";
import { Proof } from "./proof";

export const metadata: Metadata = { title: "Pembuktian Stage 1A" };

export default function Page() {
  return <Proof />;
}
