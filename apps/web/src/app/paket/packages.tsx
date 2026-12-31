"use client";

import Link from "next/link";
import { api } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import type { Package } from "@/lib/partners";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";

export function Packages() {
  const packages = useLoad("packages", () => api<{ data: Package[] }>("/partner-packages"));

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Paket mitra</h1>
      <p className={styles.subnav}>
        <Link href="/mitra">Direktori mitra</Link>  <Link href="/mitra-saya">Ajukan atau kelola mitra</Link>
      </p>
      <p>Harga sama untuk semua wilayah, dibayar di muka untuk 12 bulan lewat transfer ke rekening organisasi.</p>
      <Loaded {...packages}>
        {({ data }) => (
          <>
            {data.map((item) => (
              <Card key={item.code} title={item.name}>
                {item.highlight_label && <p>{item.highlight_label}</p>}
                <p>
                  <strong>{rupiah(item.price_yearly)} / tahun</strong> (setara {rupiah(item.price_monthly_equivalent)} / bulan)
                </p>
                <ul className={styles.list}>
                  {item.benefits.map((benefit) => (
                    <li key={benefit.key}>
                      {benefit.included ? "✓" : "✗"} {benefit.label}
                      {benefit.included && typeof benefit.value !== "boolean" ? `: ${benefit.value}` : ""}
                    </li>
                  ))}
                </ul>
              </Card>
            ))}
          </>
        )}
      </Loaded>
    </main>
  );
}
