import { useState } from 'react';
import { ActivityIndicator, Image, Pressable, Text, TextInput, View } from 'react-native';

import { api, type Page } from './api';
import { useFetch } from './Events';
import { wib } from './event-api';
import { rupiah } from './finance';
import { Failed, useSend } from './Forum';
import { newKey } from './registration-types';
import { variantName, type Order, type Product } from './shop-api';
import { Button, Card, styles, Photo } from './ui';

/** Katalog dan detail produk. Bisa dilihat tanpa login; memesan butuh akun. */
export function Shop({ token }: { token: string | null }) {
  const [selected, setSelected] = useState<number | null>(null);
  const list = useFetch(() => api<Page<Product>>('/products', { token: token ?? undefined }), 'products');

  if (selected !== null) {
    return <Detail key={selected} id={selected} token={token} back={() => setSelected(null)} />;
  }

  return (
    <Card title="Merchandise">
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.text}>Belum ada produk.</Text>
      ) : (
        list.data.data.map((product) => (
          <Pressable key={product.id} accessibilityRole="button" onPress={() => setSelected(product.id)} style={styles.tile}>
            <Photo name={`product-${product.id}`} />
            <Text style={styles.price}>{rupiah(product.base_price)}</Text>
            <Text style={styles.subheading}>{product.name}</Text>
            <Text style={styles.muted}>
              {product.organization.name}
              {product.mode === 'preorder' ? ' · pre-order' : ''}
            </Text>
          </Pressable>
        ))
      )}
      <Button secondary label="Muat ulang" onPress={list.reload} />
    </Card>
  );
}

function Detail({ id, token, back }: { id: number; token: string | null; back: () => void }) {
  const product = useFetch(() => api<{ data: Product }>(`/products/${id}`, { token: token ?? undefined }), `${id}`);
  const [order, setOrder] = useState<Order | null>(null);
  const data = product.data?.data;

  return (
    <Card title="Detail produk">
      <Button secondary label="Kembali ke katalog" onPress={back} />
      {product.error && <Failed message={product.error} retry={product.reload} />}
      {!data ? (
        !product.error && <ActivityIndicator />
      ) : (
        <>
          {data.photos.length === 0 && <Photo name={`product-${data.id}`} />}
          {data.photos.map((photo) => (
            <Image key={photo.id} source={{ uri: photo.url }} style={styles.preview} resizeMode="cover" />
          ))}
          <View style={styles.profile}>
            <Text style={styles.heading}>{data.name}</Text>
            {data.variants.length > 0 && <Text style={styles.price}>Mulai {rupiah(Math.min(...data.variants.map((v) => v.price)))}</Text>}
            <Text style={styles.muted}>Dijual {data.organization.name}</Text>
          </View>
          {data.description && <Text style={styles.text}>{data.description}</Text>}
          {data.preorder_closes_at && <Text style={styles.text}>Pre-order ditutup {wib(data.preorder_closes_at)}</Text>}
          {data.variants.map((v) => (
            <Text key={v.id} style={styles.text}>
              {variantName(v)} · {rupiah(v.price)}
              {v.available !== null ? ` · sisa ${v.available}` : ''}
            </Text>
          ))}
          {order ? (
            <Text style={styles.text} accessibilityRole="alert">
              Pesanan {order.number} dibuat, {rupiah(order.total)}. Bayar sebelum {wib(order.hold_expires_at)} lewat Pesanan saya.
            </Text>
          ) : !token ? (
            <Text style={styles.muted}>Masuk atau buat akun untuk memesan.</Text>
          ) : data.can_order ? (
            <Checkout token={token} product={data} ordered={setOrder} />
          ) : (
            <Text style={styles.muted}>Produk ini belum bisa Anda pesan.</Text>
          )}
        </>
      )}
    </Card>
  );
}

function Checkout({ token, product, ordered }: { token: string; product: Product; ordered: (order: Order) => void }) {
  const rates = product.shipping_rates ?? [];
  const [variant, setVariant] = useState(() => product.variants.find((v) => v.available !== 0)?.id);
  const [rate, setRate] = useState(rates[0]?.id);
  const [quantity, setQuantity] = useState('1');
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [address, setAddress] = useState('');
  // Kunci kirim diganti setiap isian berubah, agar ketuk ganda tidak membuat dua pesanan.
  const [key, setKey] = useState(newKey);
  const { busy, error, run } = useSend();
  const pickup = rates.find((r) => r.id === rate)?.is_pickup ?? false;
  const change = (set: () => void) => {
    set();
    setKey(newKey());
  };

  if (rates.length === 0) return <Text style={styles.muted}>Penjual belum mengisi cara kirim.</Text>;

  const submit = () =>
    run(async () => {
      const { data } = await api<{ data: Order }>('/orders', {
        method: 'POST',
        token,
        idempotencyKey: key,
        body: {
          items: [{ variant_id: variant, quantity: Number(quantity) }],
          shipping_rate_id: rate,
          recipient_name: name,
          recipient_phone: phone,
          address: pickup ? null : address,
        },
      });
      ordered(data);
    });

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Varian</Text>
      {product.variants.map((v) => (
        <Button
          key={v.id}
          label={`${v.id === variant ? '● ' : '○ '}${variantName(v)}`}
          disabled={v.available === 0}
          onPress={() => change(() => setVariant(v.id))}
        />
      ))}
      <Text style={styles.subheading}>Cara kirim</Text>
      {rates.map((r) => (
        <Button key={r.id} secondary label={`${r.id === rate ? '● ' : '○ '}${r.name} · ${rupiah(r.fee)}`} onPress={() => change(() => setRate(r.id))} />
      ))}
      <TextInput accessibilityLabel="Jumlah" placeholder="Jumlah" keyboardType="number-pad" value={quantity} onChangeText={(v) => change(() => setQuantity(v))} style={styles.input} />
      <TextInput accessibilityLabel="Nama penerima" placeholder="Nama penerima" value={name} onChangeText={(v) => change(() => setName(v))} style={styles.input} />
      <TextInput accessibilityLabel="Nomor HP penerima" placeholder="Nomor HP penerima" keyboardType="phone-pad" value={phone} onChangeText={(v) => change(() => setPhone(v))} style={styles.input} />
      {!pickup && (
        <TextInput accessibilityLabel="Alamat pengiriman" placeholder="Alamat pengiriman" multiline value={address} onChangeText={(v) => change(() => setAddress(v))} style={styles.input} />
      )}
      {error && <Text style={styles.text} accessibilityRole="alert">{error}</Text>}
      <Button
        label={busy ? 'Memproses…' : 'Buat pesanan'}
        disabled={busy || !variant || !name || !phone || (!pickup && !address)}
        onPress={submit}
      />
    </View>
  );
}
