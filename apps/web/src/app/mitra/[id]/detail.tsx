"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { api, type Page } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import type { PartnerDetail, Review, Voucher } from "@/lib/partners";
import { Card, Loaded, LoginForm } from "../../bukti/proof";
import { useToken } from "../../bukti/session";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import screen from "../../screens.module.css";
import { Gallery, ReportForm, useSend } from "../../komunitas/parts";
import { Summary } from "../directory";

export function Detail({ id }: { id: string }) {
  const token = useToken();
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const [tab, setTab] = useState("ulasan");
  const partner = useLoad(`partner-${id}-${version}-${token}`, () => api<{ data: PartnerDetail }>(`/partners/${id}`, { token }));
  const reviews = useLoad(`reviews-${id}-${version}-${token}`, () => api<Page<Review>>(`/partners/${id}/reviews`, { token }));

  return (
    <main className={styles.page}>
      <p>
        <Link href="/mitra">Direktori mitra</Link>
      </p>
      <Loaded {...partner}>
        {({ data }) => (
          <>
            {data.highlights[0]?.media[0] ? (
              // eslint-disable-next-line @next/next/no-img-element -- URL bertanda tangan dari API
              <img className={screen.cover} src={data.highlights[0].media[0].variants.full.url} alt="" />
            ) : (
              <div className={screen.cover} />
            )}
            <header className={screen.profile}>
              <h1 className={styles.title}>{data.business_name}</h1>
              <div className={screen.stats}>
                <p>
                  <b>{data.rating.count ? data.rating.average : "-"}</b>
                  <span>rating anggota</span>
                </p>
                <p>
                  <b>{data.rating.count}</b>
                  <span>ulasan</span>
                </p>
                <p>
                  <b>{data.listings.length}</b>
                  <span>barang</span>
                </p>
              </div>
              <Summary partner={data} />
              <p>
                Jam buka: {data.hours ?? "-"}. Layanan: {data.services ?? "-"}{" "}
                {data.maps_url && (
                  <a href={data.maps_url} target="_blank" rel="noreferrer">
                    Peta
                  </a>
                )}
              </p>
            </header>
            <div className={screen.tabs} role="group" aria-label="Isi profil">
              {["ulasan", "barang"].map((name) => (
                <button key={name} type="button" className={styles.secondary} aria-pressed={tab === name} onClick={() => setTab(name)}>
                  {name === "ulasan" ? "Ulasan" : "Barang"}
                </button>
              ))}
            </div>
            {data.highlights.map((highlight) => (
              <Card key={highlight.id} title={`Highlight ${highlight.title}`}>
                <Gallery photos={highlight.media} />
              </Card>
            ))}
            {tab === "barang" && data.listings.length > 0 && (
              <Card title="Listing">
                <ul className={styles.list}>
                  {data.listings.map((listing) => (
                    <li key={listing.id}>
                      {listing.title} · {rupiah(listing.price)}
                    </li>
                  ))}
                </ul>
                {data.showcases.map((showcase) => (
                  <p key={showcase.id}>
                    Etalase {showcase.name}: {showcase.listing_ids.length} barang
                  </p>
                ))}
              </Card>
            )}
            {token && data.can.contact && <Contact token={token} partner={data} changed={changed} />}
            {token && data.can.review && <ReviewForm token={token} id={data.id} changed={changed} />}
            {token && <Vouchers token={token} partner={data.id} version={version} changed={changed} />}
            {token && <ReportForm token={token} type="partner" id={data.id} />}
          </>
        )}
      </Loaded>
      {tab === "ulasan" && (
      <Card title="Ulasan anggota">
        <Loaded {...reviews}>
          {({ data }) =>
            data.length === 0 ? (
              <p>Belum ada ulasan.</p>
            ) : (
              <ul className={styles.list}>
                {data.map((review) => (
                  <li key={review.id}>
                    <p>
                      {review.rating}/5 · {review.author.name}: {review.body}
                    </p>
                    {review.reply && <p>Balasan mitra: {review.reply}</p>}
                    {token && review.can_report && <ReportForm token={token} type="ulasan" id={review.id} />}
                  </li>
                ))}
              </ul>
            )
          }
        </Loaded>
      </Card>
      )}
      {!token && (
        <Card title="Masuk sebagai anggota">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

function Contact({ token, partner, changed }: { token: string; partner: PartnerDetail; changed: () => void }) {
  const { busy, error, send, run } = useSend(token, changed);
  const [url, setUrl] = useState<string | null>(null);

  async function ask(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    await send(`/partners/${partner.id}/inquiries`, { type: form.get("type"), body: form.get("body") });
  }

  return (
    <Card title="Hubungi">
      <button
        type="button"
        disabled={busy}
        onClick={() =>
          run(async () => {
            const result = await api<{ data: { url: string } }>(`/partners/${partner.id}/whatsapp-click`, { method: "POST", token });
            setUrl(result.data.url);
          })
        }
      >
        Tampilkan WhatsApp
      </button>
      {url && (
        <p>
          <a href={url} target="_blank" rel="noreferrer">
            Buka WhatsApp
          </a>
        </p>
      )}
      {partner.can.leads && (
        <>
          <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`/partners/${partner.id}/leads`, { type: "servis" })}>
            Minta jadwal servis
          </button>
          <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`/partners/${partner.id}/leads`, { type: "penawaran" })}>
            Minta penawaran
          </button>
        </>
      )}
      <form onSubmit={ask} className={styles.form}>
        <label>
          Jenis pesan
          <select name="type">
            <option value="chat">Tanya</option>
            <option value="komplain">Komplain</option>
          </select>
        </label>
        <label>
          Pesan
          <input name="body" required maxLength={1000} />
        </label>
        <button type="submit" disabled={busy}>
          Kirim pesan
        </button>
      </form>
      {error && <p role="alert">{error}</p>}
    </Card>
  );
}

function ReviewForm({ token, id, changed }: { token: string; id: number; changed: () => void }) {
  const { busy, error, send } = useSend(token, changed);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    await send(`/partners/${id}/reviews`, { rating: Number(form.get("rating")), body: form.get("body") });
  }

  return (
    <Card title="Tulis ulasan">
      <form onSubmit={submit} className={styles.form}>
        <label>
          Bintang
          <select name="rating" defaultValue="5">
            {[5, 4, 3, 2, 1].map((n) => (
              <option key={n} value={n}>
                {n}
              </option>
            ))}
          </select>
        </label>
        <label>
          Ulasan
          <input name="body" required maxLength={1000} />
        </label>
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          Kirim ulasan
        </button>
      </form>
    </Card>
  );
}

function Vouchers({ token, partner, version, changed }: { token: string; partner: number; version: number; changed: () => void }) {
  const vouchers = useLoad(`vouchers-${partner}-${version}`, () => api<{ data: Voucher[] }>("/vouchers", { token }));
  const { busy, error, send } = useSend(token, changed);
  const mine = vouchers.state.kind === "done" ? vouchers.state.data.data.filter((v) => v.partner.id === partner) : [];

  if (mine.length === 0) return null;

  return (
    <Card title="Voucher anggota">
      <ul className={styles.list}>
        {mine.map((voucher) => (
          <li key={voucher.id}>
            <p>
              {voucher.title} · {voucher.terms} · sampai {voucher.valid_until} · sisa {voucher.quota - voucher.claimed}
            </p>
            {voucher.code ? (
              <p>Kode Anda: {voucher.code}</p>
            ) : (
              <button type="button" disabled={busy} onClick={() => send(`/vouchers/${voucher.id}/claim`)}>
                Klaim
              </button>
            )}
          </li>
        ))}
      </ul>
      {error && <p role="alert">{error}</p>}
    </Card>
  );
}
