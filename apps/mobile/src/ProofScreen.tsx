import { useCallback, useEffect, useState, type ReactNode } from 'react';
import {
  ActivityIndicator,
  Pressable,
  ScrollView,
  StatusBar,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';

import {
  api,
  ApiError,
  tokenStore,
  type Me,
  type Motorcycle,
  type Organization,
  type Page,
  type Profile,
} from './api';
import { API_URL, fetchHealth } from './health';
import { PERMISSION_LABELS, SCOPE_LABELS, type Grant } from './permissions';

type Load<T> =
  | { kind: 'loading' }
  | { kind: 'done'; data: T }
  | { kind: 'error'; error: ApiError };

/** `key` mengenali permintaan; hasil milik key lain dianggap masih memuat. */
function useLoad<T>(key: string, load: () => Promise<T>) {
  const [attempt, setAttempt] = useState(0);
  const current = `${key}#${attempt}`;
  const [result, setResult] = useState<{ key: string; state: Load<T> } | null>(null);

  useEffect(() => {
    let active = true;
    load().then(
      (data) => active && setResult({ key: current, state: { kind: 'done', data } }),
      (error: ApiError) => active && setResult({ key: current, state: { kind: 'error', error } }),
    );
    return () => {
      active = false;
    };
    // `load` dibuat ulang setiap render; `current` sudah mewakili isinya.
  }, [current]);

  const state: Load<T> = result?.key === current ? result.state : { kind: 'loading' };
  return { state, retry: () => setAttempt((n) => n + 1) };
}

export default function ProofScreen() {
  // undefined = token tersimpan masih dibaca.
  const [token, setToken] = useState<string | null | undefined>(undefined);
  const [notice, setNotice] = useState<string | null>(null);

  useEffect(() => {
    tokenStore.get().then(setToken, () => setToken(null));
  }, []);

  const signOut = useCallback((message: string | null) => {
    setNotice(message);
    setToken(null);
    tokenStore.clear().catch(() => {});
  }, []);

  return (
    <ScrollView
      style={styles.screen}
      contentContainerStyle={styles.content}
      keyboardShouldPersistTaps="handled"
    >
      <Text style={styles.title}>Pembuktian Stage 1A</Text>
      <ApiStatus />
      {token === undefined ? (
        <ActivityIndicator />
      ) : token ? (
        <Account key={token} token={token} signOut={signOut} />
      ) : (
        <Card title="Status login">
          <Text style={styles.text}>Belum masuk.</Text>
          {notice && <Text style={styles.text}>{notice}</Text>}
          <LoginForm
            onToken={(value) => {
              setNotice(null);
              setToken(value);
            }}
          />
        </Card>
      )}
      <Organizations />
    </ScrollView>
  );
}

function ApiStatus() {
  const health = useLoad('health', () =>
    fetchHealth().catch(() => {
      throw new ApiError('offline', 'Gagal terhubung ke API.');
    }),
  );

  return (
    <Card title="Status API">
      <Loaded {...health}>
        {(data) => (
          <Text style={styles.text}>{data.status === 'ok' ? 'API terhubung.' : 'API bermasalah.'}</Text>
        )}
      </Loaded>
      <Text style={styles.muted}>{API_URL}</Text>
    </Card>
  );
}

function Card({ title, children }: { title: string; children: ReactNode }) {
  return (
    <View style={styles.card}>
      <Text style={styles.heading} accessibilityRole="header">
        {title}
      </Text>
      {children}
    </View>
  );
}

function Button({
  label,
  onPress,
  disabled,
}: {
  label: string;
  onPress: () => void;
  disabled?: boolean;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      disabled={disabled}
      onPress={onPress}
      style={[styles.button, disabled && styles.disabled]}
    >
      <Text style={styles.buttonText}>{label}</Text>
    </Pressable>
  );
}

function Loaded<T>({
  state,
  retry,
  children,
}: {
  state: Load<T>;
  retry: () => void;
  children: (data: T) => ReactNode;
}) {
  if (state.kind === 'loading') return <ActivityIndicator />;
  if (state.kind === 'error') {
    return (
      <>
        <Text style={styles.text} accessibilityRole="alert">
          {state.error.message}
        </Text>
        <Button label="Coba lagi" onPress={retry} />
      </>
    );
  }
  return <>{children(state.data)}</>;
}

function LoginForm({ onToken }: { onToken: (token: string) => void }) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      const { data } = await api<{ data: { token: string } }>('/auth/login', {
        method: 'POST',
        body: { email: email.trim(), password, device_name: 'mobile' },
      });
      await tokenStore.set(data.token);
      onToken(data.token);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Token tidak dapat disimpan.');
      setBusy(false);
    }
  }

  return (
    <>
      <TextInput
        accessibilityLabel="Email"
        autoCapitalize="none"
        autoComplete="email"
        keyboardType="email-address"
        onChangeText={setEmail}
        placeholder="Email"
        style={styles.input}
        value={email}
      />
      <TextInput
        accessibilityLabel="Password"
        autoCapitalize="none"
        onChangeText={setPassword}
        placeholder="Password"
        secureTextEntry
        style={styles.input}
        value={password}
      />
      {error && (
        <Text style={styles.text} accessibilityRole="alert">
          {error}
        </Text>
      )}
      <Button
        label={busy ? 'Memproses…' : 'Masuk'}
        disabled={busy || !email || !password}
        onPress={submit}
      />
    </>
  );
}

function Account({
  token,
  signOut,
}: {
  token: string;
  signOut: (message: string | null) => void;
}) {
  const me = useLoad('me', () => api<{ data: Me }>('/me', { token }));
  const expired = me.state.kind === 'error' && me.state.error.code === 'unauthenticated';

  useEffect(() => {
    if (expired) signOut('Sesi berakhir. Silakan masuk lagi.');
  }, [expired, signOut]);

  async function logout() {
    // Token lokal tetap dibuang walau server tidak terjangkau.
    await api('/auth/logout', { method: 'POST', token }).catch(() => {});
    signOut(null);
  }

  return (
    <>
      <Card title="Status login">
        <Loaded {...me}>
          {({ data }) => (
            <Text style={styles.text}>
              Masuk sebagai {data.name} ({data.email})
            </Text>
          )}
        </Loaded>
        <Button label="Keluar" onPress={logout} />
      </Card>
      <MyPermissions token={token} />
      <Card title="Profil saya">
        <Loaded {...me}>
          {({ data }) =>
            data.member ? (
              <MemberDetail token={token} />
            ) : (
              <Text style={styles.text}>Akun ini belum menjadi anggota.</Text>
            )
          }
        </Loaded>
      </Card>
    </>
  );
}

function MyPermissions({ token }: { token: string }) {
  const grants = useLoad('permissions', () => api<{ data: Grant[] }>('/me/permissions', { token }));

  return (
    <Card title="Izin saya">
      <Loaded {...grants}>
        {({ data }) =>
          data.length === 0 ? (
            <Text style={styles.text}>Akun ini tidak memegang jabatan dengan izin kelola.</Text>
          ) : (
            <>
              {data.map((grant, index) => (
                <View key={index}>
                  <Text style={styles.subheading}>
                    {grant.position} · {grant.organization.name}
                  </Text>
                  <Text style={styles.muted}>Sampai {grant.term.ends_on}</Text>
                  {grant.permissions.map((p) => (
                    <Text key={`${p.code}-${p.scope}`} style={styles.text}>
                      {PERMISSION_LABELS[p.code] ?? p.code} ({SCOPE_LABELS[p.scope]})
                    </Text>
                  ))}
                </View>
              ))}
            </>
          )
        }
      </Loaded>
    </Card>
  );
}

function MemberDetail({ token }: { token: string }) {
  const profile = useLoad('profile', () => api<{ data: Profile }>('/me/profile', { token }));
  const motorcycles = useLoad('motorcycles', () =>
    api<{ data: Motorcycle[] }>('/me/motorcycles', { token }),
  );

  return (
    <>
      <Loaded {...profile}>
        {({ data }) => (
          <>
            <Text style={styles.text}>Nama: {data.full_name}</Text>
            <Text style={styles.text}>Nomor anggota: {data.member_number ?? 'Belum ada'}</Text>
            <Text style={styles.text}>
              Jenis: {data.type === 'privater' ? 'Privater' : 'Anggota chapter'}
            </Text>
            <Text style={styles.text}>Status: {data.status}</Text>
            <Text style={styles.text}>
              Organisasi:{' '}
              {data.membership
                ? `${data.membership.organization.name} (${data.membership.organization.status})`
                : 'Belum tercatat'}
            </Text>
          </>
        )}
      </Loaded>
      <Text style={styles.subheading}>Motor saya</Text>
      <Loaded {...motorcycles}>
        {({ data }) =>
          data.length === 0 ? (
            <Text style={styles.text}>Belum ada motor.</Text>
          ) : (
            <>
              {data.map((m) => (
                <Text key={m.id} style={styles.text}>
                  {m.variant} ({m.year}){m.color ? `, ${m.color}` : ''}
                </Text>
              ))}
            </>
          )
        }
      </Loaded>
    </>
  );
}

function Organizations() {
  const [page, setPage] = useState(1);
  const organizations = useLoad(`organizations-${page}`, () =>
    api<Page<Organization>>(`/organizations?page=${page}`),
  );

  return (
    <Card title="Daftar organisasi">
      <Loaded {...organizations}>
        {({ data, meta }) =>
          data.length === 0 ? (
            <Text style={styles.text}>Belum ada organisasi.</Text>
          ) : (
            <>
              {data.map((o) => (
                <View key={o.id}>
                  <Text style={styles.subheading}>{o.name}</Text>
                  <Text style={styles.muted}>
                    {o.type} · {o.status}
                    {o.parent ? ` · di bawah ${o.parent.name}` : ''}
                  </Text>
                </View>
              ))}
              {meta.last_page > 1 && (
                <>
                  <Button label="Sebelumnya" disabled={page === 1} onPress={() => setPage(page - 1)} />
                  <Button
                    label="Berikutnya"
                    disabled={page === meta.last_page}
                    onPress={() => setPage(page + 1)}
                  />
                </>
              )}
            </>
          )
        }
      </Loaded>
    </Card>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: '#F7F7F5' },
  content: { padding: 16, paddingTop: (StatusBar.currentHeight ?? 44) + 16, gap: 24 },
  title: { fontSize: 22, fontWeight: '700', color: '#171717' },
  card: {
    backgroundColor: '#FFFFFF',
    borderColor: '#E5E7EB',
    borderWidth: 1,
    borderRadius: 16,
    padding: 16,
    gap: 12,
  },
  heading: { fontSize: 17, fontWeight: '700', color: '#171717' },
  subheading: { fontSize: 15, fontWeight: '600', color: '#171717' },
  text: { fontSize: 15, color: '#171717' },
  muted: { fontSize: 14, color: '#6B7280' },
  input: {
    minHeight: 48,
    borderColor: '#E5E7EB',
    borderWidth: 1,
    borderRadius: 12,
    paddingHorizontal: 12,
    color: '#171717',
  },
  button: {
    minHeight: 48,
    borderRadius: 999,
    backgroundColor: '#2323B0',
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 20,
  },
  buttonText: { color: '#FFFFFF', fontSize: 15, fontWeight: '600' },
  disabled: { opacity: 0.5 },
});
