import type { Metadata } from "next";
import { Proof } from "../bukti/proof";

export const metadata: Metadata = { title: "Akun saya" };

export default function Page() {
  return <Proof />;
}
