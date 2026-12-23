import type { Metadata } from "next";
import { Suspense } from "react";
import { Committee } from "../committee";

export const metadata: Metadata = { title: "Panitia event" };

export default function Page({ params }: PageProps<"/event/[id]/panitia">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Committee key={id} id={id} />
      ))}
    </Suspense>
  );
}
