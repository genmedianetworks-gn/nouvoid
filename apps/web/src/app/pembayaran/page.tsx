import type { Metadata } from "next";
import { Payments } from "./payments";

export const metadata: Metadata = { title: "Pembuktian Stage 2A" };

export default function Page() {
  return <Payments />;
}
