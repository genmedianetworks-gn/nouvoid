import type { Metadata } from "next";
import { CodeFlow } from "./register";

export const metadata: Metadata = { title: "Buat akun" };

export default function Page() {
  return <CodeFlow mode="daftar" />;
}
