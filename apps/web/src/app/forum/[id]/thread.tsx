"use client";

import { useState, type FormEvent } from "react";
import { api } from "@/lib/api";
import type { Photo, Post, Thread } from "@/lib/community";
import { newKey } from "@/lib/registration";
import { Card, Loaded } from "../../bukti/proof";
import { useToken } from "../../bukti/session";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { BlockButton, Gallery, Links, ReactionBar, ReportForm, RulesCard, useSend } from "../../komunitas/parts";

export function ThreadView({ id }: { id: number }) {
  const token = useToken();

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Thread</h1>
      <Links />
      {token ? <Member key={token} token={token} id={id} /> : <PublicThread id={id} />}
    </main>
  );
}

function Member({ token, id }: { token: string; id: number }) {
  const [version, setVersion] = useState(0);
  const [replyTo, setReplyTo] = useState<number | null>(null);
  const changed = () => setVersion((n) => n + 1);
  const thread = useLoad(`thread-${id}-${version}`, () => api<{ data: Thread }>(`/forum/threads/${id}`, { token }));
  const moderation = useSend(token, changed);

  return (
    <>
      <RulesCard token={token} version={version} changed={changed} />
      <Loaded {...thread}>
        {({ data }) => (
          <>
            <Card title={data.title}>
              <span className={styles.muted}>
                {data.author.name}
                {data.author.verified ? " · anggota terverifikasi" : ""} · {data.status}
              </span>
              {data.hidden_reason && <p role="status">Disembunyikan: {data.hidden_reason}</p>}
              <p style={{ whiteSpace: "pre-wrap" }}>{data.body}</p>
              <Gallery photos={data.media} />
              <ReactionBar token={token} path={`/forum/threads/${data.id}/reaction`} reactions={data.reactions} mine={data.my_reaction} changed={changed} />
              {data.can.report && (
                <>
                  <ReportForm token={token} type="thread" id={data.id} />
                  <BlockButton token={token} member={data.author.member_id} changed={changed} />
                </>
              )}
              {data.can.moderate && (
                <div className={styles.form}>
                  <button type="button" disabled={moderation.busy} onClick={() => moderation.send(`/forum/threads/${data.id}/${data.status === "dikunci" ? "unlock" : "lock"}`)}>
                    {data.status === "dikunci" ? "Buka kunci" : "Kunci"}
                  </button>
                  <button type="button" disabled={moderation.busy} onClick={() => moderation.send(`/forum/threads/${data.id}/hide`, { reason: "Melanggar aturan komunitas." })}>
                    Sembunyikan thread
                  </button>
                </div>
              )}
              {moderation.error && <p role="alert">{moderation.error}</p>}
            </Card>
            <Card title="Balasan">
              {data.posts.length === 0 && <p>Belum ada balasan.</p>}
              <ul className={styles.list}>
                {data.posts.map((post) => (
                  <PostItem key={post.id} token={token} post={post} changed={changed} reply={() => setReplyTo(post.id)} moderation={moderation} />
                ))}
              </ul>
              {data.can.reply ? (
                <Reply key={`${replyTo}-${version}`} token={token} thread={data.id} parent={replyTo} cancel={() => setReplyTo(null)} changed={() => { setReplyTo(null); changed(); }} />
              ) : (
                <p className={styles.muted}>{data.status === "dikunci" ? "Thread dikunci." : "Anda tidak bisa membalas di sini."}</p>
              )}
            </Card>
          </>
        )}
      </Loaded>
    </>
  );
}

function PostItem({
  token,
  post,
  changed,
  reply,
  moderation,
}: {
  token: string;
  post: Post;
  changed: () => void;
  reply: () => void;
  moderation: ReturnType<typeof useSend>;
}) {
  return (
    <li style={{ marginLeft: (post.depth - 1) * 16 }}>
      <span className={styles.muted}>{post.author?.name ?? (post.blocked ? "Pengguna yang Anda blokir" : "Disembunyikan moderator")}</span>
      {post.body && <p style={{ whiteSpace: "pre-wrap" }}>{post.body}</p>}
      {post.hidden_reason && <p role="status">Disembunyikan: {post.hidden_reason}</p>}
      {post.reactions && !post.hidden && (
        <ReactionBar token={token} path={`/forum/posts/${post.id}/reaction`} reactions={post.reactions} mine={post.my_reaction} changed={changed} />
      )}
      {post.can.reply && (
        <button type="button" className={styles.secondary} onClick={reply}>
          Balas
        </button>
      )}
      {post.can.report && post.author && (
        <>
          <ReportForm token={token} type="post" id={post.id} />
          <BlockButton token={token} member={post.author.member_id} changed={changed} />
        </>
      )}
      {post.can.moderate && (
        <button type="button" className={styles.secondary} onClick={() => moderation.send(`/forum/posts/${post.id}/${post.hidden ? "unhide" : "hide"}`, { reason: "Melanggar aturan komunitas." })}>
          {post.hidden ? "Tampilkan lagi" : "Sembunyikan"}
        </button>
      )}
    </li>
  );
}

function Reply({ token, thread, parent, cancel, changed }: { token: string; thread: number; parent: number | null; cancel: () => void; changed: () => void }) {
  const [key] = useState(newKey);
  const { busy, error, send } = useSend(token, changed);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    await send(`/forum/threads/${thread}/posts`, { body: form.get("body"), parent_id: parent }, "POST", key);
  }

  return (
    <form onSubmit={submit} className={styles.form}>
      <label>
        {parent ? "Membalas komentar" : "Balasan"}
        <textarea name="body" rows={3} maxLength={5000} required />
      </label>
      {parent && (
        <button type="button" className={styles.secondary} onClick={cancel}>
          Batal membalas komentar
        </button>
      )}
      {error && <p role="alert">{error}</p>}
      <button type="submit" disabled={busy}>
        Kirim balasan
      </button>
    </form>
  );
}

type PublicData = {
  title: string;
  body: string;
  author: { name: string };
  media: Photo[];
  posts: { id: number; depth: number; body: string | null; author: { name: string } | null }[];
};

function PublicThread({ id }: { id: number }) {
  const thread = useLoad(`public-thread-${id}`, () => api<{ data: PublicData }>(`/public/forum/threads/${id}`));

  return (
    <Loaded {...thread}>
      {({ data }) => (
        <Card title={data.title}>
          <span className={styles.muted}>{data.author.name}</span>
          <p style={{ whiteSpace: "pre-wrap" }}>{data.body}</p>
          <Gallery photos={data.media} />
          <ul className={styles.list}>
            {data.posts.map((post) => (
              <li key={post.id} style={{ marginLeft: (post.depth - 1) * 16 }}>
                <span className={styles.muted}>{post.author?.name ?? "Disembunyikan"}</span>
                <p>{post.body}</p>
              </li>
            ))}
          </ul>
        </Card>
      )}
    </Loaded>
  );
}
