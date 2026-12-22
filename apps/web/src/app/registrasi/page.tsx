import type { Metadata } from "next";
import { Registration } from "./registration";

export const metadata: Metadata = { title: "Registrasi (pembuktian)" };

export default function Page() {
  return <Registration />;
}
