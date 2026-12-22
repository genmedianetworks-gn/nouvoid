import type { Metadata } from "next";
import { Suspense } from "react";
import { ThreadView } from "./thread";

export const metadata: Metadata = { title: "Thread (pembuktian)" };

export default function Page({ params }: PageProps<"/forum/[id]">) {
  return (
    <Suspense fallback={<p>Memuat…</p>}>
      {params.then(({ id }) => (
        <ThreadView id={Number(id)} />
      ))}
    </Suspense>
  );
}
