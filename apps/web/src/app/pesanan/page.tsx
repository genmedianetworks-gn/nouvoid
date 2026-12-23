import type { Metadata } from "next";
import { Orders } from "./orders";

export const metadata: Metadata = { title: "Pesanan saya" };

export default function Page() {
  return <Orders />;
}
