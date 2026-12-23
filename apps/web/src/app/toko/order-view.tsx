"use client";

import { useState } from "react";
import { api } from "@/lib/api";
import { PAYMENT_LABELS, rupiah } from "@/lib/finance";
import { ORDER_STATUS, SHIPMENT_STATUS, variantName, type Order } from "@/lib/shop";
import { wib } from "@/lib/events";
import styles from "../bukti/proof.module.css";
import { Action, Form } from "../event/parts";

/** Satu pesanan. Tombol yang tampil ditentukan server lewat `actions`. */
export function OrderView({ order, token, changed }: { order: Order; token: string; changed: () => void }) {
  const [open, setOpen] = useState(false);
  const post = (path: string, body?: unknown) => () => api(path, { method: "POST", token, body });
  const { actions, invoice } = order;

  return (
    <li>
      <strong>{order.number}</strong>
      <span className={styles.muted}>
        {ORDER_STATUS[order.status]} · {rupiah(order.total)} · {order.seller.name}
      </span>
      <button type="button" className={styles.secondary} onClick={() => setOpen(!open)} aria-expanded={open}>
        {open ? "Tutup" : "Rincian"}
      </button>
      {open && (
        <div className={styles.form}>
          <ul className={styles.list}>
            {order.items.map((item) => (
              <li key={item.sku}>
                {item.quantity} × {item.product_name} ({variantName(item)}) · {rupiah(item.line_total)}
              </li>
            ))}
          </ul>
          <p>
            {order.shipping_name} · {rupiah(order.shipping_fee)}
            <span className={styles.muted}>
              {order.recipient.name} · {order.recipient.phone}
              {order.recipient.address && ` · ${order.recipient.address}`}
            </span>
          </p>
          {order.status === "menunggu_bayar" && <p>Batas bayar {wib(order.hold_expires_at)}</p>}
          {order.cancel_reason && <p>Alasan batal: {order.cancel_reason}</p>}

          {(actions.pay || actions.late_payment) && invoice.account && (
            <p>
              Transfer ke {invoice.account.bank_name} {invoice.account.account_number} a.n. {invoice.account.account_holder}
            </p>
          )}
          {actions.late_payment && (
            <p role="status">Pesanan sudah batal. Bila Anda terlanjur transfer, kirim buktinya agar uang dikembalikan.</p>
          )}
          {(actions.pay || actions.late_payment) && (
            <ProofForm
              token={token}
              path={actions.pay ? `/invoices/${invoice.id}/payments` : `/orders/${order.id}/late-payment`}
              amount={order.total}
              changed={changed}
            />
          )}
          {invoice.payments?.map((payment) => (
            <p key={payment.id}>
              Bukti {rupiah(payment.amount)}: {PAYMENT_LABELS[payment.status]}
              {payment.rejection_reason && ` (${payment.rejection_reason})`}
              {actions.confirm_late && payment.status === "menunggu_verifikasi" && (
                <Action label="Uang masuk, buka pengembalian" act={post(`/payments/${payment.id}/confirm-late`)} done={changed} />
              )}
              {!actions.confirm_late && payment.can_verify && (
                <Action label="Verifikasi pembayaran" act={post(`/payments/${payment.id}/verify`)} done={changed} />
              )}
            </p>
          ))}

          {order.shipments.map((shipment) => (
            <div key={shipment.id}>
              <p>
                {shipment.courier} · {shipment.tracking_number ?? "resi belum ada"} · {SHIPMENT_STATUS[shipment.status]}
              </p>
              {actions.add_shipment && shipment.status !== "diterima" && (
                <Form
                  button={shipment.status === "disiapkan" ? "Tandai dikirim" : "Tandai diterima"}
                  fields={[{ name: "tracking_number", label: "Nomor resi", required: false, value: shipment.tracking_number ?? "" }]}
                  send={(values) =>
                    api(`/shipments/${shipment.id}`, {
                      method: "PATCH",
                      token,
                      body: { ...values, status: shipment.status === "disiapkan" ? "dikirim" : "diterima" },
                    })
                  }
                  done={changed}
                />
              )}
            </div>
          ))}
          {order.refunds.map((refund) => (
            <p key={refund.id}>
              Pengembalian {rupiah(refund.amount)}: {refund.status === "menunggu" ? "menunggu ditransfer" : `ditransfer ${refund.refunded_on}`}
            </p>
          ))}

          {actions.cancel && <Action label="Batalkan pesanan" secondary act={post(`/orders/${order.id}/cancel`)} done={changed} />}
          {actions.process && <Action label="Proses pesanan" act={post(`/orders/${order.id}/process`)} done={changed} />}
          {actions.add_shipment && (
            <Form
              button="Tambah pengiriman"
              fields={[
                { name: "courier", label: "Kurir" },
                { name: "tracking_number", label: "Nomor resi", required: false },
              ]}
              send={(values) => api(`/orders/${order.id}/shipments`, { method: "POST", token, body: values })}
              done={changed}
            />
          )}
          {actions.complete && <Action label="Pesanan selesai" act={post(`/orders/${order.id}/complete`)} done={changed} />}
          {actions.cancel_by_seller && (
            <Form
              button="Batalkan dan kembalikan uang"
              fields={[{ name: "reason", label: "Alasan batal" }]}
              send={(values) => api(`/orders/${order.id}/cancel-by-seller`, { method: "POST", token, body: values })}
              done={changed}
            />
          )}
        </div>
      )}
    </li>
  );
}

function ProofForm({ token, path, amount, changed }: { token: string; path: string; amount: number; changed: () => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  return (
    <form
      className={styles.form}
      onSubmit={async (event) => {
        event.preventDefault();
        setBusy(true);
        setError(null);
        try {
          await api(path, { method: "POST", token, body: new FormData(event.currentTarget) });
          changed();
        } catch (e) {
          setError((e as Error).message);
        }
        setBusy(false);
      }}
    >
      <input type="hidden" name="amount" value={amount} />
      <label>
        Tanggal transfer
        <input name="transferred_on" type="date" required />
      </label>
      <label>
        Bukti transfer (foto atau PDF)
        <input name="proof" type="file" accept="image/jpeg,image/png,application/pdf" required />
      </label>
      {error && <p role="alert">{error}</p>}
      <button type="submit" disabled={busy}>
        {busy ? "Mengirim…" : "Kirim bukti bayar"}
      </button>
    </form>
  );
}
