"use client";

import { useState } from "react";
import { api, type Page } from "@/lib/api";
import type { Order } from "@/lib/shop";
import { Card, Loaded } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { OrderView } from "../toko/order-view";
import { Frame, SignIn } from "../toko/parts";

export function Orders() {
  const token = useToken();

  return <Frame title="Pesanan saya">{token ? <Mine key={token} token={token} /> : <SignIn />}</Frame>;
}

function Mine({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const orders = useLoad(`orders-${version}`, () => api<Page<Order>>("/me/orders", { token }));
  // Daftar lama tetap tampil selagi memuat ulang, supaya rincian yang terbuka tidak tertutup.
  const [shown, setShown] = useState<Order[] | null>(null);
  if (orders.state.kind === "done" && orders.state.data.data !== shown) setShown(orders.state.data.data);

  return (
    <Card title="Daftar pesanan">
      {shown ? (
        shown.length === 0 ? (
          <p>Belum ada pesanan.</p>
        ) : (
          <ul className={styles.list}>
            {shown.map((order) => (
              <OrderView key={order.id} order={order} token={token} changed={() => setVersion((n) => n + 1)} />
            ))}
          </ul>
        )
      ) : (
        <Loaded {...orders}>{() => null}</Loaded>
      )}
    </Card>
  );
}
