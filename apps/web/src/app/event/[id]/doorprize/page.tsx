import type { Metadata } from "next";
import { Suspense } from "react";
import { Doorprize } from "../doorprize";

export const metadata: Metadata = { title: "Doorprize" };

export default function Page({ params }: PageProps<"/event/[id]/doorprize">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Doorprize key={id} id={id} />
      ))}
    </Suspense>
  );
}
