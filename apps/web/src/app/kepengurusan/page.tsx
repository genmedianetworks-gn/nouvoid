import type { Metadata } from "next";
import { Governance } from "./governance";

export const metadata: Metadata = { title: "Komunitas" };

export default function Page() {
  return <Governance />;
}
