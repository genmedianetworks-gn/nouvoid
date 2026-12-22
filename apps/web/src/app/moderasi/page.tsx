import type { Metadata } from "next";
import { Moderation } from "./queue";

export const metadata: Metadata = { title: "Antrean moderasi (pembuktian)" };

export default function Page() {
  return <Moderation />;
}
