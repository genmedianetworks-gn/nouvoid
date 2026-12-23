import type { Metadata } from "next";
import { Suspense } from "react";
import { Budget } from "../budget";

export const metadata: Metadata = { title: "Anggaran event" };

export default function Page({ params }: PageProps<"/event/[id]/anggaran">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Budget key={id} id={id} />
      ))}
    </Suspense>
  );
}
