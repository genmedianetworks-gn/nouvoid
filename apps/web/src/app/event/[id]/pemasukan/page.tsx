import type { Metadata } from "next";
import { Suspense } from "react";
import { Income } from "../income";

export const metadata: Metadata = { title: "Pemasukan event" };

export default function Page({ params }: PageProps<"/event/[id]/pemasukan">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Income key={id} id={id} />
      ))}
    </Suspense>
  );
}
