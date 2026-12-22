import type { Metadata } from "next";
import { Forum } from "./forum";

export const metadata: Metadata = { title: "Forum (pembuktian)" };

export default function Page() {
  return <Forum />;
}
