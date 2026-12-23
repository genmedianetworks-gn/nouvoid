import type { Metadata } from "next";
import { Suspense } from "react";
import { Attendees } from "../attendees";

export const metadata: Metadata = { title: "Daftar hadir dan check-in" };

export default function Page({ params }: PageProps<"/event/[id]/peserta">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <Attendees key={id} id={id} />
      ))}
    </Suspense>
  );
}
