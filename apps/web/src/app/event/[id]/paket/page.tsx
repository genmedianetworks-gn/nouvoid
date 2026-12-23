import type { Metadata } from "next";
import { Suspense } from "react";
import { Packages } from "../packages";

export const metadata: Metadata = { title: "Paket tiket" };

export default function Page({ params }: PageProps<"/event/[id]/paket">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Packages key={id} id={id} />
      ))}
    </Suspense>
  );
}
