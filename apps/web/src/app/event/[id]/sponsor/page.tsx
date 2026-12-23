import type { Metadata } from "next";
import { Suspense } from "react";
import { Sponsors } from "../sponsors";

export const metadata: Metadata = { title: "Sponsor event" };

export default function Page({ params }: PageProps<"/event/[id]/sponsor">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Sponsors key={id} id={id} />
      ))}
    </Suspense>
  );
}
