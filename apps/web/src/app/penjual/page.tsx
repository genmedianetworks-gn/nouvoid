import type { Metadata } from "next";
import { Seller } from "./seller";

export const metadata: Metadata = { title: "Panel penjual" };

export default function Page() {
  return <Seller />;
}
