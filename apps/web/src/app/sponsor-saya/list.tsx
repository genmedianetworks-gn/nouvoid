"use client";

import Link from "next/link";
import { useState } from "react";
import { api } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import type { Sponsorship } from "@/lib/sponsors";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Frame } from "../event/parts";
import { SponsorshipCard } from "../event/sponsorship-card";

export function MySponsorships() {
  const token = useToken();
  const [version, setVersion] = useState(0);

  return (
    <Frame title="Sponsorship saya">
      {token ? (
        <List token={token} version={version} changed={() => setVersion((n) => n + 1)} />
      ) : (
        <Card title="Masuk dulu">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </Frame>
  );
}

function List({ token, version, changed }: { token: string; version: number; changed: () => void }) {
  const list = useLoad(`my-sponsorships-${version}`, () => api<{ data: Sponsorship[] }>("/me/sponsorships", { token }));

  return (
    <Loaded {...list}>
      {({ data }) =>
        data.length === 0 ? (
          <p>Belum ada sponsorship yang dihubungkan ke akun ini.</p>
        ) : (
          <>
            {data.map((row) => (
              <Card key={row.id} title={row.event.title}>
                {row.fund_usage && (
                  <p>
                    Dana event {rupiah(row.fund_usage.income)}, terpakai {rupiah(row.fund_usage.expense)}
                    {row.fund_usage.surplus_transferred > 0 && `, sisa dipindah ke kas umum ${rupiah(row.fund_usage.surplus_transferred)}`}.
                    {row.fund_usage.report_published && (
                      <>
                        {" "}
                        <strong>Laporan event sudah terbit.</strong> <Link href={`/event/${row.event.id}/laporan`}>Buka laporan</Link>
                      </>
                    )}
                  </p>
                )}
                <p>
                  {row.invoice && <Link href="/pembayaran">Bayar tagihan</Link>}
                </p>
                <ul className={styles.list}>
                  <SponsorshipCard row={row} token={token} changed={changed} />
                </ul>
              </Card>
            ))}
          </>
        )
      }
    </Loaded>
  );
}
