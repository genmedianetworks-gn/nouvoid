import type { Metadata } from "next";
import { Catalog } from "./catalog";

export const metadata: Metadata = { title: "Merchandise" };

export default function Page() {
  return <Catalog />;
}
