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
  const queue = useLoad(`approvals-${version}`, () =>
    api<{ data: QueueRequest[] }>("/me/approvals", { token }),
  );

  return (
    <Card title="Menunggu suara saya">
      <Loaded {...queue}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Tidak ada yang menunggu suara Anda.</p>
          ) : (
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
          )
        }
      </Loaded>
    </Card>
  );
}
