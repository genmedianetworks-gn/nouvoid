import * as ImagePicker from 'expo-image-picker';
import { useState } from 'react';
import { ActivityIndicator, Image, Pressable, Text, TextInput, View } from 'react-native';
import QRCode from 'react-native-qrcode-svg';

import { api } from './api';
import { useFetch } from './Events';
import { wib, type EventDetail } from './event-api';
import { rupiah, uploadProof, type Proof } from './finance';
import { Failed, useSend } from './Forum';
import { newKey } from './registration-types';
import { TICKET_STATUS, type Ticket, type TicketTypes } from './ticket-api';
import { Button, Card, styles } from './ui';

/** Pilihan tiket pada detail event berbayar. */
export function TicketShop({ token, event }: { token: string | null; event: EventDetail }) {
  const types = useFetch(
    () => api<TicketTypes>(`/events/${event.id}/ticket-types`, { token: token ?? undefined }),
    `types-${event.id}`,
  );
  const [selected, setSelected] = useState<number | null>(null);
  const [name, setName] = useState('');
  const [agreed, setAgreed] = useState(false);
  const [key, setKey] = useState(newKey);
  const [bought, setBought] = useState<Ticket | null>(null);
  const { busy, error, run } = useSend();

  if (bought) {
    return (
      <View style={styles.stack}>
        <Text style={styles.subheading}>Pesanan dibuat</Text>
        <TicketView token={token!} ticket={bought} changed={() => { setBought(null); types.reload(); }} />
      </View>
    );
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Tiket</Text>
      {types.error && <Failed message={types.error} retry={types.reload} />}
      {!types.data ? (
        !types.error && <ActivityIndicator />
      ) : types.data.data.length === 0 ? (
        <Text style={styles.muted}>Tiket belum dijual.</Text>
      ) : (
        <>
          {types.data.data.map((type) => (
            <Pressable
              key={type.id}
              accessibilityRole="radio"
              accessibilityState={{ selected: selected === type.id, disabled: !type.on_sale || type.remaining === 0 }}
              disabled={!type.on_sale || type.remaining === 0}
              onPress={() => { setSelected(type.id); setKey(newKey()); }}
              style={{ minHeight: 48, justifyContent: 'center' }}>
              <Text style={styles.text}>
                {selected === type.id ? '◉' : '○'} {type.name} · {rupiah(type.price)}
              </Text>
              <Text style={styles.muted}>
                {type.remaining === 0 ? 'Habis' : !type.on_sale ? 'Penjualan ditutup' : `Sisa ${type.remaining} · bayar dalam ${type.payment_hours} jam`}
              </Text>
            </Pressable>
          ))}
          {/* Aturan pengembalian tampil sebelum pembayaran. */}
          <Text style={styles.text}>{types.data.refund_policy}</Text>
          {!token ? (
            <Text style={styles.muted}>Masuk ke akun untuk membeli tiket.</Text>
          ) : (
            <>
              <TextInput accessibilityLabel="Nama peserta" placeholder="Nama peserta" value={name} onChangeText={(v) => { setName(v); setKey(newKey()); }} style={styles.input} />
              <Pressable accessibilityRole="checkbox" accessibilityState={{ checked: agreed }} onPress={() => setAgreed(!agreed)} style={{ minHeight: 48, justifyContent: 'center' }}>
                <Text style={styles.text}>{agreed ? '☑' : '☐'} Saya mengerti aturan pengembalian di atas</Text>
              </Pressable>
              <Button
                label={busy ? 'Memesan…' : 'Pesan tiket'}
                disabled={busy || selected === null || !name.trim() || !agreed}
                onPress={() =>
                  run(async () => {
                    const { data } = await api<{ data: Ticket }>(`/events/${event.id}/tickets`, {
                      method: 'POST',
                      token,
                      body: { ticket_type_id: selected, attendee_name: name, accept_refund_policy: agreed },
                      idempotencyKey: key,
                    });
                    setBought(data);
                    setKey(newKey());
                  })
                }
              />
            </>
          )}
        </>
      )}
      {error && <Failed message={error} />}
    </View>
  );
}

export function MyTickets({ token }: { token: string }) {
  const list = useFetch(() => api<{ data: Ticket[] }>('/me/tickets', { token }), 'tickets');
  const [selected, setSelected] = useState<number | null>(null);

  return (
    <Card title="Tiket saya">
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.text}>Belum ada tiket.</Text>
      ) : (
        list.data.data.map((ticket) => (
          <View key={ticket.id} style={styles.stack}>
            <Text style={styles.subheading}>{ticket.event.title}</Text>
            <Text style={styles.muted}>
              {ticket.type} · {ticket.attendee_name} · {TICKET_STATUS[ticket.status]}
            </Text>
            <Button label={selected === ticket.id ? 'Tutup' : 'Rincian'} onPress={() => setSelected(selected === ticket.id ? null : ticket.id)} />
            {selected === ticket.id && <TicketView token={token} ticket={ticket} changed={list.reload} />}
          </View>
        ))
      )}
      <Button label="Muat ulang" onPress={list.reload} />
    </Card>
  );
}

type Account = { bank_name: string; account_number: string; account_holder: string };

/** Pembayaran tiket, lalu QR setelah bendahara memverifikasi. */
function TicketView({ token, ticket, changed }: { token: string; ticket: Ticket; changed: () => void }) {
  const [proof, setProof] = useState<Proof | null>(null);
  // Hari ini menurut WIB.
  const [date, setDate] = useState(() => new Date(Date.now() + 7 * 3_600_000).toISOString().slice(0, 10));
  const invoice = useFetch(
    () => api<{ data: { account?: Account } }>(`/invoices/${ticket.invoice.id}`, { token }),
    `invoice-${ticket.invoice.id}`,
  );
  const { busy, error, run } = useSend();
  const account = invoice.data?.data.account;
  const payable = ticket.can_pay || ticket.can_send_late_payment;

  async function pick() {
    const result = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images'], quality: 0.8 });
    if (result.canceled) return;
    const asset = result.assets[0];
    const type = asset.mimeType ?? 'image/jpeg';
    setProof({ uri: asset.uri, type, name: asset.fileName ?? `bukti.${type.split('/')[1]}` });
  }

  const act = async (work: () => Promise<unknown>) => {
    if (await run(work)) {
      setProof(null);
      changed();
    }
  };

  return (
    <View style={styles.stack}>
      <Text style={styles.text}>
        {TICKET_STATUS[ticket.status]} · {rupiah(ticket.price)} · {ticket.invoice.number}
      </Text>
      {ticket.qr && (
        <View style={{ gap: 12, alignItems: 'center' }}>
          <View accessibilityLabel="QR tiket" style={{ padding: 16, backgroundColor: '#FFFFFF' }}>
            <QRCode value={ticket.qr} size={220} />
          </View>
          <Text style={styles.muted} selectable>
            {ticket.qr}
          </Text>
        </View>
      )}
      {ticket.status === 'menunggu_bayar' && <Text style={styles.text}>Batas bayar {wib(ticket.pay_before)}</Text>}
      {ticket.invoice.payment_pending && <Text style={styles.text}>Bukti Anda sedang diperiksa bendahara.</Text>}
      {ticket.invoice.rejection_reason && <Text style={styles.text}>Bukti ditolak: {ticket.invoice.rejection_reason}</Text>}
      <Text style={styles.muted}>{ticket.refund_policy}</Text>

      {payable && account && (
        <>
          {ticket.can_send_late_payment && (
            <Text style={styles.text}>Tiket sudah lepas. Bila terlanjur transfer, kirim buktinya agar uang dikembalikan.</Text>
          )}
          <Text style={styles.text}>
            Transfer {rupiah(ticket.price)} ke {account.bank_name} {account.account_number} a.n. {account.account_holder}
          </Text>
          <TextInput accessibilityLabel="Tanggal transfer (YYYY-MM-DD)" value={date} onChangeText={setDate} style={styles.input} />
          <Button label={proof ? 'Ganti bukti' : 'Pilih bukti dari galeri'} onPress={pick} />
          {proof && <Image source={{ uri: proof.uri }} style={styles.preview} resizeMode="contain" />}
          <Button
            label={busy ? 'Mengunggah…' : 'Unggah bukti'}
            disabled={busy || !proof}
            onPress={() =>
              act(() =>
                uploadProof(token, ticket.can_pay ? ticket.invoice.id : `/tickets/${ticket.id}/late-payment`, { amount: String(ticket.price), transferred_on: date }, proof!),
              )
            }
          />
        </>
      )}
      {ticket.can_cancel && (
        <Button label="Batalkan tiket" disabled={busy} onPress={() => act(() => api(`/tickets/${ticket.id}/cancel`, { method: 'POST', token }))} />
      )}
      {error && <Failed message={error} />}
    </View>
  );
}
