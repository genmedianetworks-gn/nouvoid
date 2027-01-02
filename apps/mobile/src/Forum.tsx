import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Image, Pressable, Text, TextInput, View } from 'react-native';

import { api, ApiError, type Page } from './api';
import {
  block,
  report,
  REPORT_REASONS,
  type Author,
  type Category,
  type Rules,
  type Thread,
  type ThreadSummary,
} from './community';
import { newKey } from './registration-types';
import { Avatar, Button, Card, Photo, styles } from './ui';

/** Muat data dari server; `reload` dipanggil setelah ada perubahan. */
export function useData<T>(path: string, token: string) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<string | null>(null);

  const reload = useCallback(() => {
    setError(null);
    api<T>(path, { token }).then(setData, (e: ApiError) => setError(e.message));
  }, [path, token]);

  useEffect(reload, [reload]);

  return { data, error, reload };
}

export function useSend() {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function run(work: () => Promise<unknown>) {
    setBusy(true);
    setError(null);
    try {
      await work();
      return true;
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Aksi gagal.');
      return false;
    } finally {
      setBusy(false);
    }
  }

  return { busy, error, run };
}

export function Failed({ message, retry }: { message: string; retry?: () => void }) {
  return (
    <>
      <Text style={styles.text} accessibilityRole="alert">
        {message}
      </Text>
      {retry && <Button secondary label="Coba lagi" onPress={retry} />}
    </>
  );
}

export function MyForum({ token }: { token: string }) {
  const rules = useData<{ data: Rules }>('/community/rules', token);
  const categories = useData<{ data: Category[] }>('/forum/categories', token);
  const [category, setCategory] = useState<Category | null>(null);
  const [thread, setThread] = useState<number | null>(null);
  const { busy, error, run } = useSend();

  async function accept(version: string) {
    const done = await run(() => api('/community/rules/accept', { method: 'POST', token, body: { version } }));
    if (done) rules.reload();
  }

  return (
    <Card title="Threads">
      {rules.data && !rules.data.data.accepted && (
        <>
          {rules.data.data.rules.map((rule) => (
            <Text key={rule} style={styles.muted}>
              • {rule}
            </Text>
          ))}
          <Button label="Saya setuju dengan aturan" disabled={busy} onPress={() => accept(rules.data!.data.version)} />
          {error && <Failed message={error} />}
        </>
      )}
      {categories.error ? (
        <Failed message={categories.error} retry={categories.reload} />
      ) : !categories.data ? (
        <ActivityIndicator />
      ) : (
        <View style={styles.chips}>
          {categories.data.data.map((c) => (
            <Button
              key={c.id}
              secondary={category?.id !== c.id}
              label={c.name}
              onPress={() => {
                setCategory(c);
                setThread(null);
              }}
            />
          ))}
        </View>
      )}
      {thread ? (
        <ThreadDetail key={thread} token={token} id={thread} back={() => setThread(null)} />
      ) : (
        category && <Threads key={category.id} token={token} category={category} open={setThread} />
      )}
    </Card>
  );
}

function Threads({ token, category, open }: { token: string; category: Category; open: (id: number) => void }) {
  const list = useData<Page<ThreadSummary>>(`/forum/categories/${category.id}/threads`, token);
  const [title, setTitle] = useState('');
  const [body, setBody] = useState('');
  const [key, setKey] = useState(newKey);
  const { busy, error, run } = useSend();

  async function submit() {
    const done = await run(() =>
      api(`/forum/categories/${category.id}/threads`, {
        method: 'POST',
        token,
        idempotencyKey: key,
        body: { title: title.trim(), body: body.trim() },
      }),
    );
    if (done) {
      setTitle('');
      setBody('');
      setKey(newKey());
      list.reload();
    }
  }

  if (list.error) return <Failed message={list.error} retry={list.reload} />;
  if (!list.data) return <ActivityIndicator />;

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>{category.name}</Text>
      {list.data.data.length === 0 && <Text style={styles.text}>Belum ada thread.</Text>}
      {list.data.data.map((t) => (
        <Pressable key={t.id} accessibilityRole="button" onPress={() => open(t.id)} style={styles.tile}>
          {t.cover ? <Image source={{ uri: t.cover }} style={styles.media} resizeMode="contain" /> : <Photo name={`thread-${t.id}`} />}
          <View style={styles.tileBody}>
            <Avatar name={t.author.name} />
            <View style={styles.grow}>
              <Text style={styles.subheading}>{t.title}</Text>
              <Text style={styles.muted}>{t.author.name}</Text>
            </View>
            <View style={styles.count}>
              <Text style={styles.countNumber}>{t.replies_count}</Text>
              <Text style={styles.muted}>balasan</Text>
            </View>
          </View>
        </Pressable>
      ))}
      {category.can_post ? (
        <>
          <TextInput accessibilityLabel="Judul thread" onChangeText={setTitle} placeholder="Judul" style={styles.input} value={title} />
          <TextInput accessibilityLabel="Isi thread" multiline onChangeText={setBody} placeholder="Isi" style={styles.input} value={body} />
          {error && <Failed message={error} />}
          <Button label="Kirim thread" disabled={busy || !title.trim() || !body.trim()} onPress={submit} />
        </>
      ) : (
        <Text style={styles.muted}>Anda hanya bisa membaca kategori ini.</Text>
      )}
    </View>
  );
}

function ThreadDetail({ token, id, back }: { token: string; id: number; back: () => void }) {
  const thread = useData<{ data: Thread }>(`/forum/threads/${id}`, token);
  const [body, setBody] = useState('');
  const [parent, setParent] = useState<number | null>(null);
  const [key, setKey] = useState(newKey);
  const { busy, error, run } = useSend();

  async function submit() {
    const done = await run(() =>
      api(`/forum/threads/${id}/posts`, {
        method: 'POST',
        token,
        idempotencyKey: key,
        body: { body: body.trim(), parent_id: parent },
      }),
    );
    if (done) {
      setBody('');
      setParent(null);
      setKey(newKey());
      thread.reload();
    }
  }

  if (thread.error) {
    return (
      <>
        <Failed message={thread.error} retry={thread.reload} />
        <Button secondary label="Kembali" onPress={back} />
      </>
    );
  }
  if (!thread.data) return <ActivityIndicator />;
  const data = thread.data.data;

  return (
    <View style={styles.stack}>
      <Button secondary label="Kembali" onPress={back} />
      <Text style={styles.subheading}>{data.title}</Text>
      <Text style={styles.muted}>
        {data.author.name}
        {data.status === 'dikunci' ? ' · dikunci' : ''}
      </Text>
      <Text style={styles.text}>{data.body}</Text>
      {data.media.map((m) => (
        <Image key={m.id} accessibilityLabel={m.alt_text ?? 'Foto'} source={{ uri: m.variants.thumb.url }} style={styles.media} resizeMode="contain" />
      ))}
      {data.can.report && <Safety token={token} type="thread" id={data.id} author={data.author} changed={thread.reload} />}
      {data.posts.map((post) => (
        <View key={post.id} style={{ marginLeft: (post.depth - 1) * 16, gap: 8 }}>
          <Text style={styles.muted}>
            {post.author?.name ?? (post.blocked ? 'Pengguna yang Anda blokir' : 'Disembunyikan moderator')}
          </Text>
          {post.body && <Text style={styles.text}>{post.body}</Text>}
          {post.can.reply && <Button label="Balas komentar ini" onPress={() => setParent(post.id)} />}
          {post.can.report && post.author && (
            <Safety token={token} type="post" id={post.id} author={post.author} changed={thread.reload} />
          )}
        </View>
      ))}
      {data.can.reply ? (
        <>
          <TextInput
            accessibilityLabel="Balasan"
            multiline
            onChangeText={setBody}
            placeholder={parent ? 'Balasan untuk komentar' : 'Balasan'}
            style={styles.input}
            value={body}
          />
          {parent && <Button secondary label="Batal membalas komentar" onPress={() => setParent(null)} />}
          {error && <Failed message={error} />}
          <Button label="Kirim balasan" disabled={busy || !body.trim()} onPress={submit} />
        </>
      ) : (
        <Text style={styles.muted}>Anda tidak bisa membalas di sini.</Text>
      )}
    </View>
  );
}

/** Laporkan dan blokir: wajib tersedia di aplikasi yang memuat konten pengguna. */
function Safety({
  token,
  type,
  id,
  author,
  changed,
}: {
  token: string;
  type: string;
  id: number;
  author: Author;
  changed: () => void;
}) {
  const [open, setOpen] = useState(false);
  const [sent, setSent] = useState(false);
  const { busy, error, run } = useSend();

  async function send(reason: string) {
    if (await run(() => report(token, type, id, reason))) setSent(true);
  }

  async function blockAuthor() {
    if (await run(() => block(token, author.member_id))) changed();
  }

  return (
    <>
      <Button secondary label={open ? 'Tutup' : 'Laporkan atau blokir'} onPress={() => setOpen(!open)} />
      {open && (
        <>
          {sent ? (
            <Text style={styles.text}>Laporan terkirim.</Text>
          ) : (
            REPORT_REASONS.map((r) => (
              <Button key={r} secondary label={`Laporkan: ${r.replaceAll('_', ' ')}`} disabled={busy} onPress={() => send(r)} />
            ))
          )}
          <Button secondary label={`Blokir ${author.name}`} disabled={busy} onPress={blockAuthor} />
          {error && <Failed message={error} />}
        </>
      )}
    </>
  );
}
