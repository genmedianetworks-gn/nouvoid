import type { Metadata } from "next";
import { Suspense } from "react";
import { Detail } from "./detail";

export const metadata: Metadata = { title: "Profil mitra (pembuktian)" };

export default function Page({ params }: PageProps<"/mitra/[id]">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Detail key={id} id={id} />
      ))}
    </Suspense>
  );
}
