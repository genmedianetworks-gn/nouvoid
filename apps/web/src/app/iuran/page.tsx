import type { Metadata } from "next";
import { Dues } from "./dues";

export const metadata: Metadata = { title: "Iuran (pembuktian)" };

export default function Page() {
  return <Dues />;
}
