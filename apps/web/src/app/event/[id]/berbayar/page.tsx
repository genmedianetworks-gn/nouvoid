import type { Metadata } from "next";
import { Suspense } from "react";
import { Paid } from "../paid";

export const metadata: Metadata = { title: "Event berbayar dan tiket" };

export default function Page({ params }: PageProps<"/event/[id]/berbayar">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Paid key={id} id={id} />
      ))}
    </Suspense>
  );
}
