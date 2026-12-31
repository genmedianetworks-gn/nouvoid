import { useCallback, useEffect, useState, type ReactNode } from 'react';
import {
  ActivityIndicator,
  Pressable,
  ScrollView,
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
import { Appeals } from './Appeals';
import { MyBills } from './Bills';
import { Documents } from './Documents';
import { Elections } from './Elections';
import { MyExpenses } from './Expenses';
import { MyForum } from './Forum';
import { Governance } from './Governance';
import { MyListings } from './MyListings';
import { MyMembership } from './Membership';
import { Events, NextEvent } from './Events';
import { MyPartners, PartnerDirectory } from './Partner';
import { AccountDeletion } from './AccountDeletion';
import { AccountForms } from './AccountForms';
import { AccountSecurity } from './AccountSecurity';
import { MyOrders } from './Orders';
import { MyTickets } from './Tickets';
import { OrgReports } from './OrgReports';
import { Shop } from './Shop';
import { MyRegistration } from './Registration';
import { PERMISSION_LABELS, SCOPE_LABELS, type Grant } from './permissions';
import { Button, Card, colors, Icon, styles } from './ui';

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
  // Di sini supaya tab tetap sama sesudah masuk atau keluar.
  const [tab, setTab] = useState<Tab>('Beranda');

  useEffect(() => {
    tokenStore.get().then(setToken, () => setToken(null));
  }, []);

  const signOut = useCallback((message: string | null) => {
    setNotice(message);
    if (message) setTab('Akun');
    setToken(null);
    tokenStore.clear().catch(() => {});
  }, []);

  if (token === undefined) return <ActivityIndicator style={styles.screen} />;

  const accept = (value: string) => {
    setNotice(null);
    setToken(value);
  };

  return (
    <Tabs key={token ?? 'tamu'} tab={tab} setTab={setTab} token={token} notice={notice} signOut={signOut} onToken={accept} />
  );
}

const TABS = ['Beranda', 'Threads', 'Marketplace', 'Komunitas', 'Agenda'] as const;
const ICONS: Record<(typeof TABS)[number], string> = {
  Beranda: 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z',
  Threads: 'M21 12a8 8 0 0 1-11.6 7.1L3 21l1.9-6.4A8 8 0 1 1 21 12z',
  Marketplace: 'M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4zM3 6h18M16 10a4 4 0 0 1-8 0',
  Komunitas: 'M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM2 21a7 7 0 0 1 14 0M16 3.5a4 4 0 0 1 0 7.5M22 21a7 7 0 0 0-4-6.3',
  Agenda: 'M4 5h16v16H4zM4 10h16M8 3v4M16 3v4',
};
// Akun dibuka dari tombol di kanan atas, bukan dari tab bawah.
const PAGES = [...TABS, 'Akun'] as const;
type Tab = (typeof PAGES)[number];

/** Tab yang sudah dibuka tetap terpasang supaya isian tidak hilang saat berpindah. */
function Tabs({
  tab,
  setTab,
  token,
  notice,
  signOut,
  onToken,
}: {
  tab: Tab;
  setTab: (tab: Tab) => void;
  token: string | null;
  notice: string | null;
  signOut: (message: string | null) => void;
  onToken: (token: string) => void;
}) {
  const [visited, setVisited] = useState<Tab[]>([tab]);

  function open(next: Tab) {
    setTab(next);
    if (!visited.includes(next)) setVisited([...visited, next]);
  }

  const signIn = (
    <Card title="Perlu masuk">
      <Text style={styles.text}>Masuk lewat Akun untuk memakai bagian ini.</Text>
      <Button label="Buka Akun" onPress={() => open('Akun')} />
    </Card>
  );

  const content: Record<Tab, ReactNode> = {
    Beranda: (
      <>
        <NextEvent open={() => open('Agenda')} />
        <OrgReports token={token} />
        <Documents token={token} />
      </>
    ),
    Threads: token ? <MyForum token={token} /> : signIn,
    Marketplace: (
      <>
        {token && <MyListings token={token} />}
        <Shop token={token} />
        {token && <MyOrders token={token} />}
        {token && <PartnerDirectory token={token} />}
        {token && <MyPartners token={token} />}
        {!token && signIn}
      </>
    ),
    Komunitas: (
      <>
        <Organizations />
        {token && <Governance token={token} />}
        {token && <Elections token={token} />}
        {token && <Appeals token={token} />}
      </>
    ),
    Agenda: (
      <>
        <Events token={token} />
        {token && <MyTickets token={token} />}
      </>
    ),
    Akun: token ? (
      <Account token={token} signOut={signOut} />
    ) : (
      <Card title="Masuk">
        {notice && <Text style={styles.text}>{notice}</Text>}
        <LoginForm onToken={onToken} />
        <AccountForms onToken={onToken} />
      </Card>
    ),
  };

  return (
    <View style={styles.screen}>
      {PAGES.filter((name) => visited.includes(name)).map((name) => (
        <ScrollView
          key={name}
          style={[styles.screen, name !== tab && styles.hidden]}
          contentContainerStyle={styles.content}
          keyboardShouldPersistTaps="handled"
        >
          <View style={styles.header}>
            <View style={styles.brand}>
              <View style={styles.marker} />
              <Text style={styles.title} accessibilityRole="header">
                {name === 'Beranda' ? 'Nouvo Indonesia' : name}
              </Text>
            </View>
            {name !== 'Akun' && (
              <Pressable accessibilityRole="button" onPress={() => open('Akun')} style={styles.account}>
                <Text style={styles.accountText}>{token ? 'Akun' : 'Masuk'}</Text>
              </Pressable>
            )}
          </View>
          <View style={styles.body}>{content[name]}</View>
        </ScrollView>
      ))}
      <View style={styles.tabBar} accessibilityRole="tablist">
        {TABS.map((name) => (
          <Pressable
            key={name}
            accessibilityRole="tab"
            accessibilityState={{ selected: name === tab }}
            onPress={() => open(name)}
            style={[styles.tab, name === tab && styles.tabSelected]}
          >
            <Icon d={ICONS[name]} color={name === tab ? colors.ink : colors.muted} />
            <Text style={[styles.tabText, name === tab && styles.tabActive]} numberOfLines={1} maxFontSizeMultiplier={1.2}>
              {name}
            </Text>
          </Pressable>
        ))}
      </View>
    </View>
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
        <Button secondary label="Coba lagi" onPress={retry} />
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
  // Naik setelah ada perubahan registrasi, agar tagihan dan profil dimuat ulang.
  const [version, setVersion] = useState(0);
  const me = useLoad(`me-${version}`, () => api<{ data: Me }>('/me', { token }));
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
        <Button secondary label="Keluar" onPress={logout} />
      </Card>
      <MyRegistration token={token} changed={() => setVersion((n) => n + 1)} />
      <MyMembership key={`membership-${version}`} token={token} changed={() => setVersion((n) => n + 1)} />
      <MyBills key={`dues-${version}`} token={token} path="/me/dues" title="Tagihan iuran saya" />
      <MyBills key={version} token={token} />
      <MyExpenses token={token} />
      <MyPermissions token={token} />
      <Card title="Profil saya">
        <Loaded {...me}>
          {({ data }) =>
            data.member ? (
              <MemberDetail key={version} token={token} />
            ) : (
              <Text style={styles.text}>Akun ini belum menjadi anggota.</Text>
            )
          }
        </Loaded>
      </Card>
      <AccountSecurity token={token} signOut={signOut} />
      <AccountDeletion token={token} />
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
                  <Text style={styles.muted}>{grant.term ? `Sampai ${grant.term.ends_on}` : 'Sampai pengurus baru disahkan'}</Text>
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
            {data.paid_until && (
              <Text style={styles.text}>Terbayar sampai: {data.paid_until}</Text>
            )}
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
                  <Button secondary label="Sebelumnya" disabled={page === 1} onPress={() => setPage(page - 1)} />
                  <Button
                    secondary label="Berikutnya"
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
