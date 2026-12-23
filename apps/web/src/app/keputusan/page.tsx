import type { Metadata } from "next";
import { Decisions } from "./decisions";

export const metadata: Metadata = { title: "Keputusan dan banding" };

export default function Page() {
  return <Decisions />;
}
