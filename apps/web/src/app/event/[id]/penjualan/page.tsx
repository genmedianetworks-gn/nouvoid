import type { Metadata } from "next";
import { Suspense } from "react";
import { Sales } from "../sales";

export const metadata: Metadata = { title: "Penjualan tiket" };

export default function Page({ params }: PageProps<"/event/[id]/penjualan">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Sales key={id} id={id} />
      ))}
    </Suspense>
  );
}
