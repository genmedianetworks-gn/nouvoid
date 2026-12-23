"use client";

import { api } from "@/lib/api";
import { wib, type EventDetail } from "@/lib/events";
import { rupiah } from "@/lib/finance";
import type { SizeRecap } from "@/lib/packages";
import type { TicketType } from "@/lib/sponsors";
import { Card, Loaded } from "../../bukti/proof";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action, EventPage, Form } from "../parts";

export function Packages({ id }: { id: string }) {
  return (
    <EventPage id={id} title="Paket tiket dengan barang">
      {(event, token, changed, version) =>
        event.mode !== "berbayar" ? (
          <p>Event gratis tidak punya paket.</p>
        ) : (
          <>
            <Setup event={event} token={token} changed={changed} version={version} />
            <Recap event={event} token={token} version={version} />
          </>
        )
      }
    </EventPage>
  );
}

const HANDOVER: Record<string, string> = { ambil: "Ambil di lokasi", kirim: "Dikirim", keduanya: "Pembeli memilih" };

type Types = {
  data: TicketType[];
  can_manage: boolean;
  package: { deadline_at: string | null; handover: string; shipping_fee: number };
};
type Products = { data: { id: number; name: string }[] };

function Setup({ event, token, changed, version }: { event: EventDetail; token: string; changed: () => void; version: number }) {
  const list = useLoad(`bundle-${event.id}-${version}`, async () => ({
    types: await api<Types>(`/events/${event.id}/ticket-types`, { token }),
    // Daftar kelola hanya untuk penjual; pengurus lain memakai daftar toko organisasinya.
    products: await api<Products>(`/organizations/${event.organization.id}/products`, { token }).catch(() =>
      api<Products>(`/products?organization_id=${event.organization.id}`, { token }),
    ),
  }));

  return (
    <Loaded {...list}>
      {({ types, products }) => (
        <>
          <Card title="Aturan paket">
            <p>
              Batas pesan paket: {types.package.deadline_at ? wib(types.package.deadline_at) : "belum diisi"} · serah terima{" "}
              {HANDOVER[types.package.handover]} · ongkir {rupiah(types.package.shipping_fee)}
            </p>
            {types.can_manage && (
              <Form
                button="Simpan aturan paket"
                fields={[
                  { name: "package_deadline_at", label: "Batas pesan paket (WIB)", type: "datetime-local", value: types.package.deadline_at?.slice(0, 16) },
                  {
                    name: "handover",
                    label: "Serah terima",
                    type: "select",
                    value: types.package.handover,
                    options: HANDOVER,
                  },
                  { name: "shipping_fee", label: "Ongkir rata", type: "number", value: types.package.shipping_fee },
                ]}
                send={(body) => api(`/events/${event.id}/package-settings`, { method: "PATCH", token, body })}
                done={changed}
              />
            )}
          </Card>
          <Card title="Isi paket per jenis tiket">
            {types.data.length === 0 && <p>Tambah jenis tiket dulu di halaman event berbayar.</p>}
            <ul className={styles.list}>
              {types.data.map((type) => (
                <li key={type.id}>
                  <strong>
                    {type.name} · {rupiah(type.price)}
                  </strong>
                  {type.items.map((item) => (
                    <span key={item.id} className={styles.muted}>
                      {item.product_name} × {item.quantity} · {rupiah(item.unit_price)} per barang
                    </span>
                  ))}
                  {types.can_manage && (
                    <details>
                      <summary>{type.items.length ? "Ganti isi paket" : "Jadikan paket"}</summary>
                      <Form
                        button="Simpan isi paket"
                        fields={[
                          { name: "product_id", label: "Produk", type: "select", options: Object.fromEntries(products.data.map((p) => [p.id, p.name])) },
                          { name: "quantity", label: "Jumlah", type: "number", value: 1 },
                          { name: "unit_price", label: "Harga barang dalam paket", type: "number" },
                        ]}
                        send={(body) =>
                          api(`/ticket-types/${type.id}/bundle-items`, {
                            method: "PUT",
                            token,
                            body: { items: [{ ...body, product_id: Number(body.product_id) }] },
                          })
                        }
                        done={changed}
                      />
                      {type.items.length > 0 && (
                        <Action
                          secondary
                          label="Kosongkan isi paket"
                          act={() => api(`/ticket-types/${type.id}/bundle-items`, { method: "PUT", token, body: { items: [] } })}
                          done={changed}
                        />
                      )}
                    </details>
                  )}
                </li>
              ))}
            </ul>
          </Card>
        </>
      )}
    </Loaded>
  );
}

function Recap({ event, token, version }: { event: EventDetail; token: string; version: number }) {
  const list = useLoad(`recap-${event.id}-${version}`, () => api<SizeRecap>(`/events/${event.id}/size-recap`, { token }).catch(() => null));

  return (
    <Card title="Rekap ukuran untuk vendor">
      <Loaded {...list}>
        {(recap) =>
          !recap ? (
            <p>Akun ini tidak bisa melihat rekap.</p>
          ) : (
            <>
              <p role="status">
                {recap.final ? "Final: batas pesan sudah lewat dan tidak ada yang menunggu bayar." : "Sementara, angka masih bisa berubah."}
              </p>
              <ul className={styles.list}>
                {recap.data.map((row) => (
                  <li key={row.variant_id}>
                    <strong>
                      {row.product_name} {row.size} {row.sleeve && `lengan ${row.sleeve}`} {row.color}
                    </strong>
                    <span className={styles.muted}>
                      {row.sku} · lunas {row.paid} · menunggu bayar {row.waiting}
                    </span>
                  </li>
                ))}
              </ul>
              {recap.data.length === 0 && <p>Belum ada pesanan paket.</p>}
            </>
          )
        }
      </Loaded>
    </Card>
  );
}
