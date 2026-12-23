import type { Metadata } from "next";
import { Suspense } from "react";
import { Spending } from "../spending";

export const metadata: Metadata = { title: "Pengeluaran event" };

export default function Page({ params }: PageProps<"/event/[id]/pengeluaran">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Spending key={id} id={id} />
      ))}
    </Suspense>
  );
}
