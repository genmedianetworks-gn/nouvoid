"use client";

import Link from "next/link";
import { useState } from "react";
import { api, type Page } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import type { Grant } from "@/lib/governance";
import { variantName, type Order, type Product, type Refund, type ShippingRate } from "@/lib/shop";
import { Card, Loaded } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Action, Form } from "../event/parts";
import { OrderView } from "../toko/order-view";
import { Frame, SignIn } from "../toko/parts";

export function Seller() {
  const token = useToken();

  return <Frame title="Panel penjual">{token ? <Shops key={token} token={token} /> : <SignIn />}</Frame>;
}

function Shops({ token }: { token: string }) {
  const grants = useLoad("grants", () => api<{ data: Grant[] }>("/me/permissions", { token }));
  const [selected, setSelected] = useState<number | null>(null);

  return (
    <Loaded {...grants}>
      {({ data }) => {
        const shops = data.filter((g) => g.permissions.some((p) => p.code === "merchandise.sell")).map((g) => g.organization);
        const current = shops.find((o) => o.id === selected) ?? shops[0];
        if (!current) return <p>Akun ini tidak punya izin menjual.</p>;

        return (
          <>
            <label>
              Organisasi{" "}
              <select value={current.id} onChange={(e) => setSelected(Number(e.target.value))}>
                {[...new Map(shops.map((o) => [o.id, o])).values()].map((o) => (
                  <option key={o.id} value={o.id}>
                    {o.name}
                  </option>
                ))}
              </select>
            </label>
            <div key={current.id} className={styles.form}>
              <Shop token={token} id={current.id} />
            </div>
          </>
        );
      }}
    </Loaded>
  );
}

function Shop({ token, id }: { token: string; id: number }) {
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const [tab, setTab] = useState("pesanan");
  const tabs = { pesanan: "Pesanan", produk: "Produk", pengaturan: "Ongkir dan kas" };

  return (
    <>
      <div className={styles.pager}>
        {Object.entries(tabs).map(([value, label]) => (
          <button key={value} type="button" className={tab === value ? undefined : styles.secondary} aria-pressed={tab === value} onClick={() => setTab(value)}>
            {label}
          </button>
        ))}
      </div>
      {tab === "pesanan" && <Sales token={token} id={id} version={version} changed={changed} />}
      {tab === "produk" && <Products token={token} id={id} version={version} changed={changed} />}
      {tab === "pengaturan" && <Settings token={token} id={id} version={version} changed={changed} />}
    </>
  );
}

type Props = { token: string; id: number; version: number; changed: () => void };

function Sales({ token, id, version, changed }: Props) {
  const orders = useLoad(`sales-${id}-${version}`, () => api<Page<Order>>(`/organizations/${id}/orders`, { token }));
  const refunds = useLoad(`refunds-${id}-${version}`, () => api<{ data: Refund[] }>(`/organizations/${id}/order-refunds`, { token }));
  const [shown, setShown] = useState<Order[] | null>(null);
  if (orders.state.kind === "done" && orders.state.data.data !== shown) setShown(orders.state.data.data);

  return (
    <>
      <Card title="Pesanan masuk">
        <p>
          Bukti transfer diperiksa di <Link href="/pembayaran">antrean pembayaran</Link>.
        </p>
        {shown ? (
          shown.length === 0 ? (
            <p>Belum ada pesanan.</p>
          ) : (
            <ul className={styles.list}>
              {shown.map((order) => (
                <OrderView key={order.id} order={order} token={token} changed={changed} />
              ))}
            </ul>
          )
        ) : (
          <Loaded {...orders}>{() => null}</Loaded>
        )}
      </Card>
      <Card title="Pengembalian dana">
        <Loaded {...refunds}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Tidak ada.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((refund) => (
                  <li key={refund.id}>
                    {refund.order_number} · {rupiah(refund.amount)}
                    <span className={styles.muted}>
                      {refund.cause === "terlambat" ? "Bayar terlambat" : "Dibatalkan penjual"} ·{" "}
                      {refund.status === "menunggu" ? "menunggu ditransfer" : `ditransfer ${refund.refunded_on}`}
                    </span>
                    {refund.status === "menunggu" && (
                      <Form
                        button="Catat sudah ditransfer"
                        fields={[
                          { name: "bank_reference", label: "Nomor referensi bank" },
                          { name: "refunded_on", label: "Tanggal", type: "date" },
                        ]}
                        send={(values) => api(`/order-refunds/${refund.id}/record`, { method: "POST", token, body: values })}
                        done={changed}
                      />
                    )}
                  </li>
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
    </>
  );
}

function Products({ token, id, version, changed }: Props) {
  const products = useLoad(`managed-products-${id}-${version}`, () => api<Page<Product>>(`/organizations/${id}/products`, { token }));

  return (
    <>
      <Card title="Produk">
        <Loaded {...products}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada produk.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((product) => (
                  <li key={product.id}>
                    <strong>{product.name}</strong>
                    <span className={styles.muted}>
                      {rupiah(product.base_price)} · {product.mode} · {product.status}
                    </span>
                    {product.variants.map((variant) => (
                      <div key={variant.id}>
                        {variant.sku} · {variantName(variant)} · {rupiah(variant.price)}
                        {product.mode === "stok" && (
                          <Form
                            button="Simpan stok"
                            fields={[{ name: "stock", label: `Stok (ditahan ${variant.reserved})`, type: "number", value: variant.stock }]}
                            send={(values) => api(`/variants/${variant.id}`, { method: "PATCH", token, body: values })}
                            done={changed}
                          />
                        )}
                      </div>
                    ))}
                    <Form
                      button="Tambah varian"
                      fields={[
                        { name: "sku", label: "SKU" },
                        { name: "size", label: "Ukuran", type: "select", required: false, options: Object.fromEntries(["", "S", "M", "L", "XL", "2XL", "3XL"].map((s) => [s, s || "Tanpa ukuran"])) },
                        { name: "sleeve", label: "Lengan", type: "select", required: false, options: { "": "Tidak ada", pendek: "Pendek", panjang: "Panjang" } },
                        { name: "color", label: "Warna", required: false },
                        { name: "stock", label: "Stok", type: "number", value: 0 },
                      ]}
                      send={(values) => api(`/products/${product.id}/variants`, { method: "POST", token, body: values })}
                      done={changed}
                    />
                    <Action
                      secondary
                      label={product.status === "aktif" ? "Arsipkan" : "Tayangkan"}
                      act={() => api(`/products/${product.id}`, { method: "PATCH", token, body: { status: product.status === "aktif" ? "diarsipkan" : "aktif" } })}
                      done={changed}
                    />
                  </li>
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
      <Card title="Produk baru">
        <Form
          key={version}
          button="Simpan sebagai draf"
          fields={[
            { name: "name", label: "Nama" },
            { name: "base_price", label: "Harga dasar", type: "number" },
            { name: "mode", label: "Mode", type: "select", options: { stok: "Stok", preorder: "Pre-order" } },
            { name: "preorder_closes_at", label: "Tutup pre-order", type: "datetime-local", required: false },
            { name: "preorder_quota", label: "Kuota pre-order", type: "number", required: false },
            { name: "visibility", label: "Terlihat oleh", type: "select", options: { publik: "Semua orang", anggota: "Anggota", chapter: "Anggota chapter ini" } },
          ]}
          send={(values) => api(`/organizations/${id}/products`, { method: "POST", token, body: values })}
          done={changed}
        />
      </Card>
    </>
  );
}

function Settings({ token, id, version, changed }: Props) {
  const rates = useLoad(`rates-${id}-${version}`, () => api<{ data: ShippingRate[] }>(`/organizations/${id}/shipping-rates`, { token }));
  const cash = useLoad(`shop-cash-${id}-${version}`, () =>
    api<{ data: null | { name: string; bank_name: string; account_number: string; balance: number; income: number; expense: number } }>(
      `/organizations/${id}/merchandise-cash`,
      { token },
    ),
  );

  return (
    <>
      <Card title="Kas merchandise">
        <Loaded {...cash}>
          {({ data }) =>
            data ? (
              <>
                <p>
                  {data.bank_name} {data.account_number}
                </p>
                <dl className={styles.facts}>
                  <dt>Penjualan</dt>
                  <dd>{rupiah(data.income)}</dd>
                  <dt>Biaya</dt>
                  <dd>{rupiah(data.expense)}</dd>
                  <dt>Saldo</dt>
                  <dd>{rupiah(data.balance)}</dd>
                </dl>
                <Link href="/pengeluaran">Catat biaya produksi</Link>
              </>
            ) : (
              <Form
                button="Buka kas merchandise"
                fields={[
                  { name: "bank_name", label: "Bank" },
                  { name: "account_number", label: "Nomor rekening" },
                  { name: "account_holder", label: "Nama pemilik rekening" },
                ]}
                send={(values) => api(`/organizations/${id}/merchandise-cash`, { method: "POST", token, body: values })}
                done={changed}
              />
            )
          }
        </Loaded>
      </Card>
      <Card title="Cara kirim">
        <Loaded {...rates}>
          {({ data }) => (
            <ul className={styles.list}>
              {data.map((rate) => (
                <li key={rate.id}>
                  {rate.name} · {rupiah(rate.fee)}
                  {!rate.is_active && " · nonaktif"}
                  <Action
                    secondary
                    label={rate.is_active ? "Nonaktifkan" : "Aktifkan"}
                    act={() => api(`/shipping-rates/${rate.id}`, { method: "PATCH", token, body: { is_active: !rate.is_active } })}
                    done={changed}
                  />
                </li>
              ))}
            </ul>
          )}
        </Loaded>
        <Form
          key={version}
          button="Tambah cara kirim"
          fields={[
            { name: "name", label: "Nama" },
            { name: "fee", label: "Ongkos", type: "number" },
            { name: "is_pickup", label: "Ambil sendiri (tanpa alamat)", type: "checkbox", required: false },
          ]}
          send={(values) => api(`/organizations/${id}/shipping-rates`, { method: "POST", token, body: values })}
          done={changed}
        />
      </Card>
    </>
  );
}
