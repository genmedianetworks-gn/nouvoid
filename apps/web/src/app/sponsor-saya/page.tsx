import type { Metadata } from "next";
import { MySponsorships } from "./list";

export const metadata: Metadata = { title: "Sponsorship saya" };

export default function Page() {
  return <MySponsorships />;
}
