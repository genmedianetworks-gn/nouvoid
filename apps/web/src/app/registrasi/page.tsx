import type { Metadata } from "next";
import { Registration } from "./registration";

export const metadata: Metadata = { title: "Registrasi" };

export default function Page() {
  return <Registration />;
}
