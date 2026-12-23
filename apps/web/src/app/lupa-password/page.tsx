import type { Metadata } from "next";
import { CodeFlow } from "../daftar/register";

export const metadata: Metadata = { title: "Lupa password" };

export default function Page() {
  return <CodeFlow mode="reset" />;
}
