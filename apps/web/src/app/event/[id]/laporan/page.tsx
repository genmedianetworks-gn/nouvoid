import type { Metadata } from "next";
import { Suspense } from "react";
import { Reports } from "../reports";

export const metadata: Metadata = { title: "Laporan event" };

export default function Page({ params }: PageProps<"/event/[id]/laporan">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Reports key={id} id={id} />
      ))}
    </Suspense>
  );
}
