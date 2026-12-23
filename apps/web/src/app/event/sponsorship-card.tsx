"use client";

import { api } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import { DELIVERABLE_STATUS, SPONSORSHIP_STATUS, type Sponsorship } from "@/lib/sponsors";
import styles from "../bukti/proof.module.css";
import { ReasonForm, useAction } from "../kas/shared";
import { FileForm } from "./file-form";
import { Action, Form } from "./parts";

/** Satu sponsorship. Dipakai halaman penyelenggara dan halaman sponsor. */
export function SponsorshipCard({ row, token, changed }: { row: Sponsorship; token: string; changed: () => void }) {
  const { busy, error, run } = useAction(changed);
  const post = (path: string, body?: unknown) => () => api(path, { method: "POST", token, body });
  const open = (path: string) => () =>
    run(async () => {
      const result = await api<{ data: { url: string } }>(path, { token });
      window.open(result.data.url, "_blank", "noopener");
    });
  const unpaid = row.invoice && (row.invoice.status === "terbit" || row.invoice.status === "sebagian") ? row.invoice : null;

  return (
    <li>
      <strong>
        {row.sponsor_name} · {row.tier.name}
      </strong>
      <span className={styles.muted}>
        {SPONSORSHIP_STATUS[row.status]} · {row.kind === "dana" ? "dana" : "barang/jasa (nilai taksiran)"} ·{" "}
        {rupiah(row.received_amount)} dari {rupiah(row.committed_amount)}
        {row.cancel_reason && ` · ${row.cancel_reason}`}
      </span>
      {row.invoice && (
        <span className={styles.muted}>
          Tagihan {row.invoice.number}: {rupiah(row.invoice.paid_amount)} dari {rupiah(row.invoice.amount)}
        </span>
      )}
      {row.receipts.map((receipt) => (
        <span key={receipt.id} className={styles.muted}>
          Diterima {receipt.received_on}: {receipt.description} ({rupiah(receipt.value)})
        </span>
      ))}

      {row.deliverables.length > 0 && <h4>Imbal balik</h4>}
      {row.deliverables.map((item) => (
        <div key={item.id}>
          <p>
            {item.description}: <strong>{DELIVERABLE_STATUS[item.status]}</strong>
            {item.note && <span className={styles.muted}>{item.note}</span>}
          </p>
          {item.has_proof && (
            <button type="button" className={styles.secondary} disabled={busy} onClick={open(`/sponsorship-deliverables/${item.id}/proof-url`)}>
              Lihat bukti
            </button>
          )}
          {item.can_decide && (
            <details>
              <summary>Tetapkan hasil</summary>
              <FileForm
                token={token}
                path={`/sponsorship-deliverables/${item.id}/decide`}
                field="photo"
                label="Foto bukti"
                button="Tandai dipenuhi"
                values={{ status: "dipenuhi" }}
                done={changed}
              />
              <ReasonForm
                label="Mengapa tidak terpenuhi"
                button="Tandai tidak dipenuhi"
                busy={busy}
                onSubmit={(note) => run(post(`/sponsorship-deliverables/${item.id}/decide`, { status: "tidak_dipenuhi", note }))}
              />
            </details>
          )}
        </div>
      ))}

      {row.agreements.map((agreement, index) => (
        <button key={agreement.id} type="button" className={styles.secondary} disabled={busy} onClick={open(`/sponsorship-agreements/${agreement.id}/url`)}>
          Lihat perjanjian {index + 1}
        </button>
      ))}
      {row.can_upload_agreement && (
        <details>
          <summary>Unggah perjanjian</summary>
          <FileForm token={token} path={`/sponsorships/${row.id}/agreements`} field="file" label="PDF atau gambar" button="Unggah" done={changed} />
        </details>
      )}

      {row.can_agree && <Action label="Setujui penawaran" act={post(`/sponsorships/${row.id}/agree`)} done={changed} />}
      {row.can_invoice && <Action label="Terbitkan tagihan" act={post(`/sponsorships/${row.id}/invoice`)} done={changed} />}
      {unpaid && !row.has_account && row.can_notify && (
        <details>
          <summary>Unggah bukti transfer mewakili sponsor</summary>
          <FileForm
            token={token}
            path={`/invoices/${unpaid.id}/payments`}
            field="proof"
            label="Bukti transfer"
            button="Kirim bukti"
            inputs={[
              { name: "amount", label: "Nominal", type: "number", value: unpaid.amount - unpaid.paid_amount },
              { name: "transferred_on", label: "Tanggal transfer", type: "date" },
            ]}
            done={changed}
          />
        </details>
      )}
      {row.public_proof_payments.map((payment) => (
        <details key={payment.id}>
          <summary>Salinan bukti untuk laporan publik ({rupiah(payment.amount)})</summary>
          <FileForm
            token={token}
            path={`/sponsorships/${row.id}/public-proofs`}
            field="file"
            label="Gambar yang nomor rekening dan namanya sudah disamarkan"
            button="Unggah salinan"
            values={{ payment_id: String(payment.id) }}
            done={changed}
          />
        </details>
      ))}
      {row.can_receive && (
        <details>
          <summary>Catat barang/jasa diterima</summary>
          <FileForm
            token={token}
            path={`/sponsorships/${row.id}/receipts`}
            field="photo"
            label="Foto (boleh kosong)"
            required={false}
            button="Catat penerimaan"
            inputs={[
              { name: "value", label: "Nilai taksiran", type: "number" },
              { name: "description", label: "Uraian" },
              { name: "received_on", label: "Tanggal diterima", type: "date" },
            ]}
            done={changed}
          />
        </details>
      )}
      {row.can_link && (
        <details>
          <summary>{row.has_account ? "Ganti akun sponsor" : "Hubungkan akun sponsor"}</summary>
          <Form
            button="Hubungkan"
            fields={[
              { name: "email", label: "Email akun sponsor", value: row.sponsor_email ?? undefined },
              { name: "reason", label: "Alasan (wajib bila berbeda atau mengganti)", required: false },
            ]}
            send={(body) => api(`/sponsorships/${row.id}/sponsor-account`, { method: "POST", token, body })}
            done={changed}
          />
        </details>
      )}
      {row.can_notify && !row.has_account && (
        <Action secondary label={row.report_notified_at ? "Sudah diberitahu" : "Tandai sponsor sudah diberitahu"} act={post(`/sponsorships/${row.id}/notified`)} done={changed} />
      )}
      {row.can_cancel && (
        <details>
          <summary>Batalkan sponsorship</summary>
          <ReasonForm
            label="Alasan"
            button="Batalkan"
            busy={busy}
            onSubmit={(reason) => run(post(`/sponsorships/${row.id}/cancel`, { reason }))}
          />
        </details>
      )}
      {error && <p role="alert">{error}</p>}
    </li>
  );
}
