import type { Metadata } from "next";
import { Payments } from "./payments";

export const metadata: Metadata = { title: "Pembayaran" };

export default function Page() {
  return <Payments />;
}
