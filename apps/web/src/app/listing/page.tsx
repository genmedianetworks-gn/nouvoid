import type { Metadata } from "next";
import { Market } from "./market";

export const metadata: Metadata = { title: "Marketplace (pembuktian)" };

export default function Page() {
  return <Market />;
}
