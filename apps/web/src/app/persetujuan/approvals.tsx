"use client";

import { useState } from "react";
import { api } from "@/lib/api";
import type { QueueRequest } from "@/lib/cashbook";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Screen, Voting } from "../kas/shared";

export function Approvals() {
  return <Screen title="Persetujuan pengeluaran">{(token) => <Queue token={token} />}</Screen>;
}

function Queue({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const [page, setPage] = useState(1);
  const queue = useLoad(`approvals-${version}-${page}`, () =>
    api<{ data: QueueRequest[]; meta: { current_page: number; last_page: number } }>(`/me/approvals?page=${page}`, { token }),
  );

  return (
    <Card title="Menunggu suara saya">
      <Loaded {...queue}>
        {({ data, meta }) =>
          data.length === 0 && meta.current_page === 1 ? (
            <p>Tidak ada yang menunggu suara Anda.</p>
          ) : (
            <>
            <ul className={styles.list}>
              {data.map((item) => (
                <li key={`${item.kind}-${item.id}`}>
                  <strong>
                    {item.kind === "expense" ? item.category : `Koreksi entri #${item.entry.id}`}
                  </strong>
                  <p>{item.kind === "expense" ? item.description : item.reason}</p>
                  {item.kind === "expense" && (
                    <span className={styles.muted}>
                      Penerima {item.recipient_name}
                      {item.submitter_is_beneficiary && " · pengaju penerima manfaat"}
                    </span>
                  )}
                  <Voting
                    token={token}
                    path={`/${item.kind}s/${item.id}`}
                    request={item}
                    changed={() => setVersion((n) => n + 1)}
                  />
                </li>
              ))}
            </ul>
            {meta.last_page > 1 && (
              <p className={styles.muted}>
                <button type="button" disabled={page === 1} onClick={() => setPage(page - 1)}>
                  Sebelumnya
                </button>{" "}
                Halaman {meta.current_page} dari {meta.last_page}{" "}
                <button type="button" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>
                  Berikutnya
                </button>
              </p>
            )}
            </>
          )
        }
      </Loaded>
    </Card>
  );
}
