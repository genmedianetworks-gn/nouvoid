"use client";

import { useState, type FormEvent } from "react";
import { api, type Page } from "@/lib/api";
import { uploadPhotos, type Listing } from "@/lib/community";
import { rupiah } from "@/lib/finance";
import { newKey } from "@/lib/registration";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Gallery, Links, ReportForm, RulesCard, useSend } from "../komunitas/parts";
import { Shell } from "../registrasi/shell";

export function Market() {
  return <Shell title="Marketplace" links={false}>{(token) => <Listings token={token} />}</Shell>;
}

function Listings({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const [query, setQuery] = useState("");
  const [mine, setMine] = useState(false);
  const changed = () => setVersion((n) => n + 1);
  const listings = useLoad(`listings-${version}-${mine}-${query}`, () =>
    api<Page<Listing>>(mine ? "/me/listings" : `/listings?${query}`, { token }),
  );

  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const entries = [...new FormData(event.currentTarget)].filter(([, v]) => v !== "") as [string, string][];
    setMine(false);
    setQuery(new URLSearchParams(entries).toString());
  }

  return (
    <>
      <Links />
      <RulesCard token={token} version={version} changed={changed} />
      <Card title="Cari">
        <form onSubmit={search} className={styles.form}>
          <label>
            Kata kunci
            <input name="q" maxLength={100} />
          </label>
          <label>
            Kategori
            <select name="category">
              <option value="">Semua</option>
              <option value="motor">Motor</option>
              <option value="sparepart">Sparepart</option>
              <option value="aksesori">Aksesori</option>
            </select>
          </label>
          <label>
            Harga maksimum
            <input name="max_price" type="number" min={0} />
          </label>
          <label>
            Lokasi
            <input name="location" maxLength={100} />
          </label>
          <button type="submit">Cari</button>
        </form>
        <button type="button" className={styles.secondary} onClick={() => setMine(!mine)}>
          {mine ? "Lihat semua listing" : "Listing saya"}
        </button>
      </Card>
      <Card title={mine ? "Listing saya" : "Listing aktif"}>
        <Loaded {...listings}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Tidak ada listing.</p>
            ) : (
              <ul className={styles.tiles}>
                {data.map((listing) => (
                  <Item key={listing.id} token={token} listing={listing} changed={changed} />
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
      <NewListing token={token} changed={changed} />
    </>
  );
}

function Item({ token, listing, changed }: { token: string; listing: Listing; changed: () => void }) {
  const { busy, error, send } = useSend(token, changed);
  const path = `/listings/${listing.id}`;

  return (
    <li>
      <span className={styles.price}>{rupiah(listing.price)}</span>
      <strong>{listing.title}</strong>
      <span className={styles.muted}>
        {listing.condition}, {listing.category}, {listing.location}
      </span>
      <span className={styles.muted}>
        {listing.seller.name}
        {listing.seller.verified ? " · penjual terverifikasi" : ""} · {listing.status}
        {listing.closed_reason ? ` (${listing.closed_reason})` : ""}
      </span>
      <p>{listing.description}</p>
      {listing.hidden && <p role="status">Disembunyikan: {listing.hidden_reason}</p>}
      <Gallery photos={listing.media} />
      {listing.whatsapp_url && (
        <a href={listing.whatsapp_url} target="_blank" rel="noreferrer">
          Hubungi lewat WhatsApp
        </a>
      )}
      <div style={{ display: "flex", flexWrap: "wrap", gap: 8 }}>
        {listing.can.sold && (
          <button type="button" disabled={busy} onClick={() => send(`${path}/sold`)}>
            Tandai terjual
          </button>
        )}
        {listing.can.close && (
          <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`${path}/close`)}>
            Tutup
          </button>
        )}
        {listing.can.renew && (
          <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`${path}/renew`)}>
            Perpanjang
          </button>
        )}
        {listing.can.moderate && (
          <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`${path}/hide`, { reason: "Melanggar aturan komunitas." })}>
            Sembunyikan
          </button>
        )}
      </div>
      {listing.can.edit && <PriceForm token={token} listing={listing} changed={changed} />}
      {listing.can.report && <ReportForm token={token} type="listing" id={listing.id} />}
      {error && <p role="alert">{error}</p>}
    </li>
  );
}

function PriceForm({ token, listing, changed }: { token: string; listing: Listing; changed: () => void }) {
  const [price, setPrice] = useState(String(listing.price));
  const { busy, error, send } = useSend(token, changed);

  return (
    <div className={styles.form}>
      <label>
        Ubah harga
        <input type="number" min={1} value={price} onChange={(e) => setPrice(e.target.value)} />
      </label>
      <button type="button" disabled={busy || !price} onClick={() => send(`/listings/${listing.id}`, { price: Number(price) }, "PATCH")}>
        Simpan harga
      </button>
      {error && <p role="alert">{error}</p>}
    </div>
  );
}

function NewListing({ token, changed }: { token: string; changed: () => void }) {
  const [key, setKey] = useState(newKey);
  const { busy, error, run } = useSend(token, changed);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const element = event.currentTarget;
    const form = new FormData(element);
    const files = form.getAll("photos").filter((f): f is File => f instanceof File && f.size > 0);
    const done = await run(async () => {
      const media_ids = await uploadPhotos(token, files);
      await api("/listings", {
        method: "POST",
        token,
        idempotencyKey: key,
        body: {
          category: form.get("category"),
          title: form.get("title"),
          description: form.get("description"),
          price: form.get("price"),
          condition: form.get("condition"),
          location: form.get("location"),
          whatsapp: form.get("whatsapp") || null,
          media_ids,
        },
      });
    });
    if (done) {
      element.reset();
      setKey(newKey());
    }
  }

  return (
    <Card title="Pasang listing">
      <form onSubmit={submit} className={styles.form}>
        <label>
          Kategori
          <select name="category">
            <option value="motor">Motor</option>
            <option value="sparepart">Sparepart</option>
            <option value="aksesori">Aksesori</option>
          </select>
        </label>
        <label>
          Judul
          <input name="title" maxLength={120} required />
        </label>
        <label>
          Keterangan
          <textarea name="description" rows={3} maxLength={5000} required />
        </label>
        <label>
          Harga (Rp)
          <input name="price" type="number" min={1} required />
        </label>
        <label>
          Kondisi
          <select name="condition">
            <option value="bekas">Bekas</option>
            <option value="baru">Baru</option>
          </select>
        </label>
        <label>
          Lokasi (kota)
          <input name="location" maxLength={100} required />
        </label>
        <label>
          WhatsApp (opsional, terlihat oleh anggota)
          <input name="whatsapp" inputMode="tel" placeholder="08…" />
        </label>
        <label>
          Foto (maksimal 5)
          <input name="photos" type="file" accept="image/jpeg,image/png,image/webp" multiple />
        </label>
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          {busy ? "Mengirim…" : "Pasang"}
        </button>
      </form>
    </Card>
  );
}
