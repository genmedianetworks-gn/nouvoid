import type { Metadata } from "next";
import { Suspense } from "react";
import { Detail } from "./detail";

export const metadata: Metadata = { title: "Isi laporan" };

export default function Page({ params }: PageProps<"/laporan-organisasi/[id]">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Detail key={id} id={id} />
      ))}
    </Suspense>
  );
}
