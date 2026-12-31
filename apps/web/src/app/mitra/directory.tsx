"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { api, type Page } from "@/lib/api";
import type { PartnerCard } from "@/lib/partners";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";

export function Summary({ partner }: { partner: PartnerCard }) {
  return (
    <>
      <p>
        {partner.kind === "bengkel" ? "Bengkel" : "Toko"} · {partner.regional.name} · {partner.address}
      </p>
      <p>
        {partner.badge ? `${partner.badge.label} · Berbayar · ${partner.badge.package}` : "Tanpa label mitra"}
        {partner.fast_response ? " · Fast Response" : ""}
      </p>
      <p>
        {partner.rating.count ? `Rating ${partner.rating.average} dari ${partner.rating.count} ulasan anggota` : "Belum ada ulasan"}
      </p>
    </>
  );
}

export function Directory() {
  const [query, setQuery] = useState("");
  const partners = useLoad(`partners-${query}`, () => api<Page<PartnerCard>>(`/partners?${query}`));

  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const entries = [...new FormData(event.currentTarget)].filter(([, v]) => v !== "") as [string, string][];
    setQuery(new URLSearchParams(entries).toString());
  }

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Direktori mitra</h1>
      <p className={styles.subnav}>
        <Link href="/paket">Paket mitra</Link>  <Link href="/mitra-saya">Mitra saya</Link>
      </p>
      <form onSubmit={search} className={styles.form}>
        <label>
          Nama usaha
          <input name="q" maxLength={100} />
        </label>
        <label>
          Jenis
          <select name="kind">
            <option value="">Semua</option>
            <option value="bengkel">Bengkel</option>
            <option value="toko">Toko</option>
          </select>
        </label>
        <button type="submit">Cari</button>
      </form>
      <Loaded {...partners}>
        {({ data }) =>
          data.length === 0 ? (
            <p>Belum ada mitra.</p>
          ) : (
            <>
              {data.map((partner) => (
                <Card key={partner.id} title={partner.business_name}>
                  <Summary partner={partner} />
                  <Link href={`/mitra/${partner.id}`}>Lihat profil</Link>
                </Card>
              ))}
            </>
          )
        }
      </Loaded>
    </main>
  );
}
