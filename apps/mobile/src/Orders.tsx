import * as ImagePicker from 'expo-image-picker';
import { useState } from 'react';
import { ActivityIndicator, Image, Text, TextInput, View } from 'react-native';

import { api, type Page } from './api';
import { useFetch } from './Events';
import { wib } from './event-api';
import { rupiah, uploadProof, type Proof } from './finance';
import { Failed, useSend } from './Forum';
import { ORDER_STATUS, variantName, type Order } from './shop-api';
import { Button, Card, styles } from './ui';

export function MyOrders({ token }: { token: string }) {
  const list = useFetch(() => api<Page<Order>>('/me/orders', { token }), 'orders');
  const [selected, setSelected] = useState<number | null>(null);

  return (
    <Card title="Pesanan saya">
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.text}>Belum ada pesanan.</Text>
      ) : (
        list.data.data.map((order) => (
          <View key={order.id} style={styles.stack}>
            <Text style={styles.subheading}>
              {order.number} · {rupiah(order.total)}
            </Text>
            <Text style={styles.muted}>
              {ORDER_STATUS[order.status]} · {order.seller.name}
            </Text>
            <Button secondary label={selected === order.id ? 'Tutup' : 'Rincian'} onPress={() => setSelected(selected === order.id ? null : order.id)} />
            {selected === order.id && <Detail token={token} order={order} changed={list.reload} />}
          </View>
        ))
      )}
      <Button secondary label="Muat ulang" onPress={list.reload} />
    </Card>
  );
}

/** Rincian, status pengiriman, dan tombol yang diizinkan server. */
function Detail({ token, order, changed }: { token: string; order: Order; changed: () => void }) {
  const [proof, setProof] = useState<Proof | null>(null);
  // Hari ini menurut WIB.
  const [date, setDate] = useState(() => new Date(Date.now() + 7 * 3_600_000).toISOString().slice(0, 10));
  const { busy, error, run } = useSend();
  const { actions, invoice } = order;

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
      {order.items.map((item) => (
        <Text key={item.sku} style={styles.text}>
          {item.quantity} × {item.product_name} ({variantName(item)})
        </Text>
      ))}
      <Text style={styles.muted}>{order.shipping_name}</Text>
      {order.status === 'menunggu_bayar' && <Text style={styles.text}>Batas bayar {wib(order.hold_expires_at)}</Text>}
      {order.cancel_reason && <Text style={styles.text}>Alasan batal: {order.cancel_reason}</Text>}

      <Text style={styles.subheading}>Pengiriman</Text>
      {order.shipments.length === 0 && <Text style={styles.muted}>Belum ada pengiriman.</Text>}
      {order.shipments.map((s) => (
        <Text key={s.id} style={styles.text}>
          {s.courier} · {s.tracking_number ?? 'resi belum ada'} · {s.status}
        </Text>
      ))}
      {invoice.payments?.map((p) => (
        <Text key={p.id} style={styles.muted}>
          Bukti bayar: {p.status}
          {p.rejection_reason ? ` · ${p.rejection_reason}` : ''}
        </Text>
      ))}
      {order.refunds.map((r) => (
        <Text key={r.id} style={styles.muted}>
          Pengembalian {rupiah(r.amount)}: {r.status}
        </Text>
      ))}

      {(actions.pay || actions.late_payment) && invoice.account && (
        <>
          {actions.late_payment && (
            <Text style={styles.text}>Pesanan sudah batal. Bila terlanjur transfer, kirim buktinya agar uang dikembalikan.</Text>
          )}
          <Text style={styles.text}>
            Transfer {rupiah(order.total)} ke {invoice.account.bank_name} {invoice.account.account_number} a.n. {invoice.account.account_holder}
          </Text>
          <TextInput accessibilityLabel="Tanggal transfer (YYYY-MM-DD)" value={date} onChangeText={setDate} style={styles.input} />
          <Button secondary label={proof ? 'Ganti bukti' : 'Pilih bukti dari galeri'} onPress={pick} />
          {proof && <Image source={{ uri: proof.uri }} style={styles.preview} resizeMode="contain" />}
          <Button
            label={busy ? 'Mengunggah…' : 'Unggah bukti'}
            disabled={busy || !proof}
            onPress={() =>
              act(() =>
                uploadProof(token, actions.pay ? invoice.id : `/orders/${order.id}/late-payment`, { amount: String(order.total), transferred_on: date }, proof!),
              )
            }
          />
        </>
      )}
      {actions.cancel && (
        <Button secondary label="Batalkan pesanan" disabled={busy} onPress={() => act(() => api(`/orders/${order.id}/cancel`, { method: 'POST', token }))} />
      )}
      {actions.complete && (
        <Button label="Barang sudah diterima" disabled={busy} onPress={() => act(() => api(`/orders/${order.id}/complete`, { method: 'POST', token }))} />
      )}
      {error && <Text style={styles.text} accessibilityRole="alert">{error}</Text>}
    </View>
  );
}
