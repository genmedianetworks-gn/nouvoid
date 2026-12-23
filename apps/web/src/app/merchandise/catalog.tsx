"use client";

import Link from "next/link";
import { useState } from "react";
import { api, type Page } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import type { Product } from "@/lib/shop";
import { Card, Loaded } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Frame } from "../toko/parts";

export function Catalog() {
  const token = useToken();
  const [page, setPage] = useState(1);
  const products = useLoad(`products-${page}-${token}`, () => api<Page<Product>>(`/products?page=${page}`, { token }));

  return (
    <Frame title="Merchandise">
      <Card title="Katalog">
        <Loaded {...products}>
          {({ data, meta }) =>
            data.length === 0 ? (
              <p>Belum ada produk.</p>
            ) : (
              <>
                <ul className={styles.list}>
                  {data.map((product) => (
                    <li key={product.id}>
                      <Link href={`/merchandise/${product.id}`}>
                        <strong>{product.name}</strong>
                      </Link>
                      <span className={styles.muted}>
                        mulai {rupiah(product.base_price)} · {product.organization.name}
                        {product.mode === "preorder" && " · pre-order"}
                      </span>
                    </li>
                  ))}
                </ul>
                {meta.last_page > 1 && (
                  <div className={styles.pager}>
                    <button type="button" disabled={page === 1} onClick={() => setPage(page - 1)}>
                      Sebelumnya
                    </button>
                    <button type="button" disabled={page === meta.last_page} onClick={() => setPage(page + 1)}>
                      Berikutnya
                    </button>
                  </div>
                )}
              </>
            )
          }
        </Loaded>
      </Card>
    </Frame>
  );
}
