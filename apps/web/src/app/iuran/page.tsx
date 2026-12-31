import type { Metadata } from "next";
import { Dues } from "./dues";

export const metadata: Metadata = { title: "Iuran" };

export default function Page() {
  return <Dues />;
}
