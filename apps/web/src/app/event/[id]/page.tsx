import type { Metadata } from "next";
import { Suspense } from "react";
import { Detail } from "./detail";

export const metadata: Metadata = { title: "Detail event" };

export default function Page({ params }: PageProps<"/event/[id]">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Detail key={id} id={id} />
      ))}
    </Suspense>
  );
}
