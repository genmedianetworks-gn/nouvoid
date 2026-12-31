import type { Metadata } from "next";
import { List } from "./list";

export const metadata: Metadata = { title: "Agenda" };

export default function Page() {
  return <List />;
}
