"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { api } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import type { Application, Queue } from "@/lib/partners";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Gallery, useSend } from "../komunitas/parts";
import { Shell } from "../registrasi/shell";

export function Screening() {
  return <Shell title="Screening mitra" links={false}>{(token) => <List token={token} />}</Shell>;
}

function List({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const queue = useLoad(`queue-${version}`, () => api<{ data: Queue }>("/partner-review-queue", { token }));
  const { busy, error, send } = useSend(token, changed);

  return (
    <>
      <p className={styles.subnav}>
        <Link href="/mitra">Direktori</Link>  <Link href="/antrean">Antrean pembayaran</Link>
      </p>
      {error && <p role="alert">{error}</p>}
      <Loaded {...queue}>
        {({ data }) => (
          <>
            {data.applications.length === 0 && <p>Tidak ada berkas menunggu.</p>}
            {data.applications.map((item) => (
              <Review key={item.id} token={token} item={item} can={data.can} changed={changed} />
            ))}
            {data.placements.map((p) => (
              <Card key={p.id} title={`Banner #${p.id}, tayang ${p.starts_at.slice(0, 10)}`}>
                <Gallery photos={p.media} />
                <button type="button" disabled={busy} onClick={() => send(`/partner-placements/${p.id}/approve`)}>
                  Setujui materi
                </button>
                <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`/partner-placements/${p.id}/reject`, { reason: "Materi tidak sesuai." })}>
                  Tolak
                </button>
              </Card>
            ))}
            {data.vouchers.map((v) => (
              <Card key={v.id} title={`Voucher ${v.partner.name}`}>
                <p>
                  {v.title} · {v.terms} · sampai {v.valid_until} · kuota {v.quota}
                </p>
                <button type="button" disabled={busy} onClick={() => send(`/partner-vouchers/${v.id}/approve`)}>
                  Setujui
                </button>
                <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`/partner-vouchers/${v.id}/reject`, { reason: "Promo menyesatkan." })}>
                  Tolak
                </button>
              </Card>
            ))}
            {data.claims.map((claim) => (
              <Card key={claim.id} title={`Klaim garansi #${claim.id}: ${claim.status}`}>
                <p>{rupiah(claim.refund_amount)}</p>
                {claim.status === "diajukan" ? (
                  <button type="button" disabled={busy} onClick={() => send(`/guarantee-claims/${claim.id}/decide`, { approve: true })}>
                    Setujui klaim
                  </button>
                ) : (
                  <form
                    className={styles.form}
                    onSubmit={(e) => {
                      e.preventDefault();
                      send(`/guarantee-claims/${claim.id}/record-refund`, Object.fromEntries(new FormData(e.currentTarget)));
                    }}
                  >
                    <label>
                      Referensi transfer
                      <input name="bank_reference" required maxLength={64} />
                    </label>
                    <label>
                      Tanggal transfer
                      <input name="transferred_on" type="date" required />
                    </label>
                    <button type="submit" disabled={busy}>
                      Catat pengembalian
                    </button>
                  </form>
                )}
              </Card>
            ))}
            {data.downgrades.map((d) => (
              <Card key={d.id} title={`Banding rating mitra #${d.partner_id}`}>
                <button type="button" disabled={busy} onClick={() => send(`/rating-downgrades/${d.id}/decide`, { uphold: true })}>
                  Turunkan paket
                </button>
                <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`/rating-downgrades/${d.id}/decide`, { uphold: false })}>
                  Terima banding
                </button>
              </Card>
            ))}
          </>
        )}
      </Loaded>
    </>
  );
}

function Review({ token, item, can, changed }: { token: string; item: Application; can: Queue["can"]; changed: () => void }) {
  const { busy, error, send } = useSend(token, changed);
  const path = `/partners/${item.id}`;

  async function withText(event: FormEvent<HTMLFormElement>, target: string, field: string) {
    event.preventDefault();
    await send(`${path}/${target}`, { [field]: new FormData(event.currentTarget).get(field) });
  }

  return (
    <Card title={`${item.business_name} (${item.kind})`}>
      <p>
        {item.regional.name} · {item.address} · pemilik {item.owner_name} ({item.owner_is_member ? "anggota" : "akun usaha"})
      </p>
      <p>
        {item.pending ? `Meminta paket ${item.pending.package.name}` : "Verifikasi ulang perubahan data"}
        {item.regional_note ? ` · masukan regional: ${item.regional_note}` : ""}
      </p>
      {item.documents.map((document) => (
        <div key={document.id}>
          <p>{document.type}</p>
          <Gallery photos={document.media} />
        </div>
      ))}
      {can.review && (
        <>
          <button type="button" disabled={busy} onClick={() => send(`${path}/approve`)}>
            Loloskan berkas
          </button>
          <form className={styles.form} onSubmit={(e) => withText(e, "reject", "reason")}>
            <label>
              Alasan tolak
              <input name="reason" required maxLength={500} />
            </label>
            <button type="submit" className={styles.secondary} disabled={busy}>
              Tolak
            </button>
          </form>
        </>
      )}
      {can.local_input && (
        <form className={styles.form} onSubmit={(e) => withText(e, "regional-input", "note")}>
          <label>
            Masukan lokal
            <input name="note" required maxLength={500} />
          </label>
          <button type="submit" disabled={busy}>
            Kirim masukan
          </button>
        </form>
      )}
      {error && <p role="alert">{error}</p>}
    </Card>
  );
}
