import type { Metadata } from "next";
import { Create } from "./create";

export const metadata: Metadata = { title: "Buat event" };

export default function Page() {
  return <Create />;
}
