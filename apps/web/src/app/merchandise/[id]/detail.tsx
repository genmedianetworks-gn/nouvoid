"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { api, ApiError } from "@/lib/api";
import { newKey } from "@/lib/cashbook";
import { wib } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import { variantName, type Order, type Product } from "@/lib/shop";
import { Card, Loaded } from "../../bukti/proof";
import { useToken } from "../../bukti/session";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import screen from "../../screens.module.css";
import { Frame, SignIn } from "../../toko/parts";

export function Detail({ id }: { id: string }) {
  const token = useToken();
  // Disimpan di sini agar tetap tampil walau produk dimuat ulang.
  const [order, setOrder] = useState<Order | null>(null);
  const product = useLoad(`product-${id}-${token}`, () => api<{ data: Product }>(`/products/${id}`, { token }));

  return (
    <Frame title="Detail produk">
      <Loaded {...product}>
        {({ data }) => (
          <>
            {data.photos[0] ? (
              // eslint-disable-next-line @next/next/no-img-element -- URL bertanda tangan dari API
              <img className={screen.cover} src={data.photos[0].url} alt={data.name} />
            ) : (
              <div className={screen.cover} />
            )}
            <header className={screen.profile}>
              <h2>{data.name}</h2>
              {data.variants.length > 0 && <b className={styles.price}>Mulai {rupiah(Math.min(...data.variants.map((v) => v.price)))}</b>}
              <span className={styles.muted}>Dijual {data.organization.name}</span>
            </header>
            <Card title="Rincian">
              {data.photos.slice(1).map((photo) => (
                // eslint-disable-next-line @next/next/no-img-element -- URL bertanda tangan dari API
                <img key={photo.id} src={photo.url} alt={data.name} className="media" />
              ))}
              {data.description && <p>{data.description}</p>}
              {data.mode === "preorder" && data.preorder_closes_at && (
                <p>Pre-order {data.preorder_open ? "ditutup" : "sudah ditutup"} {wib(data.preorder_closes_at)}</p>
              )}
              <ul className={styles.list}>
                {data.variants.map((variant) => (
                  <li key={variant.id}>
                    {variantName(variant)} · {rupiah(variant.price)}
                    {variant.available !== null && ` · sisa ${variant.available}`}
                  </li>
                ))}
              </ul>
            </Card>
            {!token && <SignIn title="Masuk untuk memesan" />}
            {token && order && (
              <Card title="Pesanan dibuat">
                <p>
                  {order.number} · {rupiah(order.total)}. Bayar sebelum {wib(order.hold_expires_at)}.
                </p>
                <Link href="/pesanan">Unggah bukti bayar di Pesanan saya</Link>
              </Card>
            )}
            {token && !order && data.can_order && <Checkout token={token} product={data} ordered={setOrder} />}
            {token && !data.can_order && <p>Produk ini belum bisa Anda pesan.</p>}
          </>
        )}
      </Loaded>
    </Frame>
  );
}

function Checkout({ token, product, ordered }: { token: string; product: Product; ordered: (order: Order) => void }) {
  const rates = product.shipping_rates ?? [];
  const [key, setKey] = useState(newKey);
  const [rate, setRate] = useState(rates[0]?.id);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const pickup = rates.find((r) => r.id === rate)?.is_pickup ?? false;

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setBusy(true);
    setError(null);
    try {
      const result = await api<{ data: Order }>("/orders", {
        method: "POST",
        token,
        idempotencyKey: key,
        body: {
          items: [{ variant_id: Number(form.get("variant_id")), quantity: Number(form.get("quantity")) }],
          shipping_rate_id: rate,
          recipient_name: form.get("recipient_name"),
          recipient_phone: form.get("recipient_phone"),
          address: form.get("address"),
        },
      });
      ordered(result.data);
    } catch (e) {
      setError((e as ApiError).message);
    }
    setBusy(false);
  }

  if (rates.length === 0) return <p>Penjual belum mengisi cara kirim.</p>;
  return (
    <Card title="Pesan">
      {/* Isian berubah berarti pesanan baru: kunci kirim diganti. */}
      <form onSubmit={submit} onChange={() => setKey(newKey())} className={styles.form}>
        <label>
          Varian
          <select name="variant_id" required>
            {product.variants.map((variant) => (
              <option key={variant.id} value={variant.id} disabled={variant.available === 0}>
                {variantName(variant)} · {rupiah(variant.price)}
              </option>
            ))}
          </select>
        </label>
        <label>
          Jumlah
          <input name="quantity" type="number" min={1} defaultValue={1} required />
        </label>
        <label>
          Cara kirim
          <select value={rate} onChange={(e) => setRate(Number(e.target.value))}>
            {rates.map((r) => (
              <option key={r.id} value={r.id}>
                {r.name} · {rupiah(r.fee)}
              </option>
            ))}
          </select>
        </label>
        <label>
          Nama penerima
          <input name="recipient_name" maxLength={150} autoComplete="name" required />
        </label>
        <label>
          Nomor HP penerima
          <input name="recipient_phone" type="tel" maxLength={20} autoComplete="tel" required />
        </label>
        {!pickup && (
          <label>
            Alamat pengiriman
            <textarea name="address" maxLength={500} rows={3} autoComplete="street-address" required />
          </label>
        )}
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          {busy ? "Memproses…" : "Buat pesanan"}
        </button>
      </form>
    </Card>
  );
}
