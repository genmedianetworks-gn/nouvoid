import type { Metadata } from "next";
import { CashBook } from "./book";

export const metadata: Metadata = { title: "Buku kas" };

export default function Page() {
  return <CashBook />;
}
