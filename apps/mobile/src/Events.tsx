import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Image, Pressable, Text, TextInput, View } from 'react-native';

import { api, ApiError, type Page } from './api';
import { BIKES } from './bikes';
import { CheckIn } from './CheckIn';
import {
  EVENT_STATUS,
  guestCall,
  guestStore,
  wib,
  type EventDetail,
  type EventSummary,
  type MyRegistration,
} from './event-api';
import { Failed, useSend } from './Forum';
import { Attendance } from './MyAttendance';
import { newKey } from './registration-types';
import { Doorprize } from './Doorprize';
import { TicketShop } from './Tickets';
import { Button, Card, colors, DateBox, Icon, Photo, styles } from './ui';

/** Muat ulang dari server; data lama tetap tampil selagi memuat. */
export function useFetch<T>(load: () => Promise<T>, key: string) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<string | null>(null);

  const reload = useCallback(() => {
    setError(null);
    load().then(setData, (e: ApiError) => setError(e.message));
    // `load` dibuat ulang setiap render; `key` sudah mewakili isinya.
  }, [key]);

  useEffect(reload, [reload]);

  return { data, error, reload };
}

/** Kopdar paling dekat, untuk Beranda: motor di panggung, rinciannya di panel bawah. */
export function NextEvent({ open }: { open: () => void }) {
  const list = useFetch(() => api<Page<EventSummary>>('/events?when=akan_datang'), 'beranda');
  const [index, setIndex] = useState(0);
  const bike = BIKES[index];
  const step = (by: number) => setIndex((index + by + BIKES.length) % BIKES.length);
  const event = list.data?.data[0];

  return (
    <View style={[styles.stage, { backgroundColor: bike.paint }]}>
      <Text style={styles.word} maxFontSizeMultiplier={1} accessibilityElementsHidden importantForAccessibility="no">
        NOUVO
      </Text>
      <Image source={{ uri: bike.uri, headers: bike.headers }} style={styles.bike} accessibilityLabel={bike.name} />
      <View style={styles.arrows}>
        <Pressable accessibilityRole="button" accessibilityLabel="Motor sebelumnya" onPress={() => step(-1)} style={styles.arrow}>
          <Icon d="M19 12H5M11 5l-7 7 7 7" color={colors.ink} />
        </Pressable>
        <Pressable accessibilityRole="button" accessibilityLabel="Motor berikutnya" onPress={() => step(1)} style={styles.arrow}>
          <Icon d="M5 12h14M13 5l7 7-7 7" color={colors.ink} />
        </Pressable>
      </View>
      <View style={styles.panel}>
        <Text style={styles.muted}>Kopdar terdekat</Text>
        {list.error ? (
          <Failed message={list.error} retry={list.reload} />
        ) : !list.data ? (
          <ActivityIndicator />
        ) : event ? (
          <>
            <Text style={styles.heading}>{event.title}</Text>
            <View style={styles.specs}>
              {[
                ['Waktu', wib(event.starts_at)],
                ['Tempat', event.location],
                ['Penyelenggara', event.organization.name],
                ['Biaya', event.mode === 'berbayar' ? 'Berbayar' : 'Gratis'],
              ].map(([label, value]) => (
                <View key={label} style={styles.spec}>
                  <Text style={styles.muted}>{label}</Text>
                  <Text style={styles.subheading}>{value}</Text>
                </View>
              ))}
            </View>
          </>
        ) : (
          <Text style={styles.text}>Belum ada jadwal kopdar.</Text>
        )}
        <Button label="Buka Agenda" onPress={open} />
      </View>
    </View>
  );
}

/** Daftar dan detail event. Bisa dipakai tanpa login. */
export function Events({ token }: { token: string | null }) {
  const [selected, setSelected] = useState<number | null>(null);
  const [past, setPast] = useState(false);
  const when = past ? 'lampau' : 'akan_datang';
  const list = useFetch(() => api<Page<EventSummary>>(`/events?when=${when}`), when);

  if (selected !== null) {
    return <Detail key={selected} id={selected} token={token} back={() => setSelected(null)} />;
  }

  return (
    <Card title="Event">
      <Button secondary label={past ? 'Lihat yang akan datang' : 'Lihat yang sudah lewat'} onPress={() => setPast(!past)} />
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.text}>Belum ada event.</Text>
      ) : (
        list.data.data.map((event) => (
          <Pressable key={event.id} accessibilityRole="button" onPress={() => setSelected(event.id)} style={styles.tile}>
            <Photo name={`event-${event.id}`} />
            <View style={styles.tileBody}>
              <DateBox iso={event.starts_at} />
              <View style={styles.grow}>
              <Text style={styles.subheading}>{event.title}</Text>
              <Text style={styles.muted}>
                {event.organization.name} · {wib(event.starts_at)}
              </Text>
              <Text style={styles.muted}>
                {EVENT_STATUS[event.status]} · {event.mode === 'berbayar' ? 'berbayar' : 'gratis'}
              </Text>
              </View>
            </View>
          </Pressable>
        ))
      )}
      <Button secondary label="Muat ulang" onPress={list.reload} />
    </Card>
  );
}

function Detail({ id, token, back }: { id: number; token: string | null; back: () => void }) {
  const event = useFetch(() => api<{ data: EventDetail }>(`/events/${id}`, { token: token ?? undefined }), `${id}`);
  const data = event.data?.data;

  return (
    <Card title="Detail event">
      <Button secondary label="Kembali ke daftar" onPress={back} />
      {event.error && <Failed message={event.error} retry={event.reload} />}
      {!data ? (
        !event.error && <ActivityIndicator />
      ) : (
        <>
          <Text style={styles.subheading}>{data.title}</Text>
          <Text style={styles.text}>
            {data.organization.name} · {EVENT_STATUS[data.status]}
          </Text>
          <Text style={styles.text}>
            {wib(data.starts_at)} di {data.location}
          </Text>
          <Text style={styles.text}>
            {data.mode === 'berbayar' ? 'Berbayar' : 'Gratis'} · {data.seats_taken} terdaftar{data.quota !== null ? ` dari ${data.quota}` : ''}
          </Text>
          {data.description && <Text style={styles.muted}>{data.description}</Text>}
          {data.mode === 'berbayar' ? (
            <TicketShop token={token} event={data} />
          ) : token ? (
            <Member token={token} event={data} changed={event.reload} />
          ) : (
            <Guest event={data} changed={event.reload} />
          )}
          <Doorprize token={token} event={data} />
          {token && data.can_attend && <CheckIn token={token} event={data} />}
        </>
      )}
    </Card>
  );
}

function Member({ token, event, changed }: { token: string; event: EventDetail; changed: () => void }) {
  const mine = useFetch(
    () => api<{ data: MyRegistration[] }>('/me/event-registrations', { token }),
    `${event.id}-${event.my_registration_id}`,
  );
  const [key] = useState(newKey);
  const [consent, setConsent] = useState(false);
  const { busy, error, run } = useSend();
  const current = mine.data?.data.find((r) => r.id === event.my_registration_id);
  const after = () => {
    mine.reload();
    changed();
  };

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Daftar hadir saya</Text>
      {current ? (
        <>
          <Attendance registration={current} />
          {current.can_cancel && (
            <Button
              secondary label="Batal hadir"
              disabled={busy}
              onPress={async () => {
                if (await run(() => api(`/event-registrations/${current.id}/cancel`, { method: 'POST', token }))) after();
              }}
            />
          )}
        </>
      ) : event.can_register ? (
        <>
          <Consent checked={consent} toggle={() => setConsent(!consent)} label="Saya setuju data saya dicatat untuk daftar hadir" />
          <Button
            label="Saya akan hadir"
            disabled={busy || !consent}
            onPress={async () => {
              const done = await run(() =>
                api(`/events/${event.id}/registrations`, { method: 'POST', token, body: { consent }, idempotencyKey: key }),
              );
              if (done) after();
            }}
          />
        </>
      ) : (
        <Text style={styles.muted}>Pendaftaran tidak tersedia untuk akun ini.</Text>
      )}
      {(error ?? mine.error) && <Failed message={(error ?? mine.error)!} />}
    </View>
  );
}

function Guest({ event, changed }: { event: EventDetail; changed: () => void }) {
  const [mine, setMine] = useState<MyRegistration | null | undefined>(undefined);
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [consent, setConsent] = useState(false);
  const [key, setKey] = useState(newKey);
  const [opened] = useState(() => Date.now());
  const { busy, error, run } = useSend();

  const load = useCallback(async () => {
    const saved = (await guestStore.all())[event.id];
    setMine(saved ? await guestCall(saved, 'GET') : null);
  }, [event.id]);

  useEffect(() => {
    load().catch(() => setMine(null));
  }, [load]);

  async function register() {
    const done = await run(async () => {
      const { data } = await api<{ data: MyRegistration }>(`/public/events/${event.id}/registrations`, {
        method: 'POST',
        body: { name, phone, consent, form_ms: Date.now() - opened },
        idempotencyKey: key,
      });
      await guestStore.set(event.id, { id: data.id, token: data.token! });
      setMine(data);
    });
    if (done) changed();
  }

  async function forget(cancel: boolean) {
    const done = await run(async () => {
      const saved = (await guestStore.all())[event.id];
      if (cancel && saved) await guestCall(saved, 'DELETE');
      await guestStore.set(event.id, null);
      setMine(null);
      setKey(newKey());
    });
    if (done) changed();
  }

  if (mine === undefined) return <ActivityIndicator />;

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Daftar hadir tanpa akun</Text>
      {mine ? (
        <>
          <Attendance registration={mine} />
          {mine.can_cancel && <Button secondary label="Batal hadir" disabled={busy} onPress={() => forget(true)} />}
          {mine.status === 'batal' && <Button label="Daftar lagi" disabled={busy} onPress={() => forget(false)} />}
        </>
      ) : event.registration_open ? (
        <>
          <TextInput accessibilityLabel="Nama" placeholder="Nama" style={styles.input} value={name} onChangeText={(v) => { setName(v); setKey(newKey()); }} />
          <TextInput accessibilityLabel="Nomor HP" placeholder="Nomor HP" keyboardType="phone-pad" style={styles.input} value={phone} onChangeText={(v) => { setPhone(v); setKey(newKey()); }} />
          <Consent checked={consent} toggle={() => setConsent(!consent)} label="Saya setuju nama dan nomor HP disimpan sampai 90 hari setelah event" />
          <Button label="Saya akan hadir" disabled={busy || !consent || !name || !phone} onPress={register} />
        </>
      ) : (
        <Text style={styles.muted}>Pendaftaran belum dibuka, sudah ditutup, atau penuh.</Text>
      )}
      {error && <Failed message={error} />}
    </View>
  );
}

function Consent({ checked, toggle, label }: { checked: boolean; toggle: () => void; label: string }) {
  return (
    <Pressable accessibilityRole="checkbox" accessibilityState={{ checked }} onPress={toggle} style={{ minHeight: 48, justifyContent: 'center' }}>
      <Text style={styles.text}>
        {checked ? '☑' : '☐'} {label}
      </Text>
    </Pressable>
  );
}
