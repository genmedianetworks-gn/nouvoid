import type { ReactNode } from 'react';
import { Image, Platform, Pressable, StatusBar, StyleSheet, Text, View } from 'react-native';
import Svg, { Path } from 'react-native-svg';
import { photoFor } from './photos';

// Kerangka netral supaya foto unggahan apa pun tidak bertabrakan. Sama dengan token web.
export const colors = {
  ink: '#18181B',
  accent: '#18181B',
  accentSoft: '#ECECEE',
  bg: '#F4F4F5',
  surface: '#FFFFFF',
  muted: '#52525B',
  line: '#E4E4E7',
  lineStrong: '#7C7C85',
  mat: '#ECECEE',
  onInk: '#D4D4D8',
};

// Nama keluarga per tebal; dimuat di App.tsx. Jangan pakai fontWeight bersamanya.
export const fonts = {
  body: 'AlbertSans_400Regular',
  medium: 'AlbertSans_500Medium',
  bold: 'AlbertSans_600SemiBold',
  display: 'AlbertSans_500Medium',
};

// Bagian tampilan yang dipakai bersama semua layar.
/** Foto contoh di atas kartu; hiasan, jadi tidak dibacakan. */
export function Photo({ name }: { name: string }) {
  return <Image source={photoFor(name)} style={styles.photo} accessibilityElementsHidden importantForAccessibility="no" />;
}

export function Card({ title, children }: { title: string; children: ReactNode }) {
  return (
    <View style={styles.card}>
      <Photo name={title} />
      <Text style={styles.heading} accessibilityRole="header">
        {title}
      </Text>
      {children}
    </View>
  );
}

export function Button({
  label,
  onPress,
  disabled,
  secondary,
}: {
  label: string;
  onPress: () => void;
  disabled?: boolean;
  /** Untuk aksi pendamping: kembali, muat ulang, pilihan. */
  secondary?: boolean;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ disabled: !!disabled, selected: secondary === false }}
      disabled={disabled}
      onPress={onPress}
      style={({ pressed }) => [styles.button, secondary && styles.secondary, pressed && styles.pressed, disabled && styles.disabled]}
    >
      <Text style={styles.buttonText}>{label}</Text>
    </Pressable>
  );
}

export function Icon({ d, color }: { d: string; color: string }) {
  return (
    <Svg width={22} height={22} viewBox="0 0 24 24" fill="none" stroke={color} strokeWidth={2} strokeLinecap="round" strokeLinejoin="round">
      <Path d={d} />
    </Svg>
  );
}

export function Avatar({ name }: { name: string }) {
  return (
    <View style={styles.avatar} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <Text style={styles.avatarText} maxFontSizeMultiplier={1.2}>
        {name.trim().charAt(0).toUpperCase()}
      </Text>
    </View>
  );
}

/** Hasil sementara: hijau setuju, merah tolak, abu belum. Angkanya ditulis di bawahnya. */
export function VoteBar({ yes, no, waiting }: { yes: number; no: number; waiting: number }) {
  return (
    <View style={styles.voteBar}>
      <View style={{ flex: yes, backgroundColor: '#17663F' }} />
      <View style={{ flex: no, backgroundColor: '#B3261E' }} />
      <View style={{ flex: waiting }} />
    </View>
  );
}

/** Kotak tanggal seperti papan penunjuk. `iso` adalah waktu dari server (WIB). */
export function DateBox({ iso }: { iso: string }) {
  const month = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'][Number(iso.slice(5, 7)) - 1];

  return (
    <View style={styles.date}>
      <Text style={styles.dateDay} maxFontSizeMultiplier={1.2}>
        {Number(iso.slice(8, 10))}
      </Text>
      <Text style={styles.dateMonth} maxFontSizeMultiplier={1.2}>
        {month}
      </Text>
    </View>
  );
}

const top = StatusBar.currentHeight ?? 44;

export const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  content: { paddingBottom: 32, gap: 16 },
  body: { paddingHorizontal: 16, gap: 16 },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 12,
    paddingTop: top + 8,
    paddingBottom: 12,
    paddingHorizontal: 16,
    backgroundColor: colors.surface,
    borderBottomWidth: 1,
    borderBottomColor: colors.line,
  },
  brand: { flexDirection: 'row', alignItems: 'center', gap: 8, flexShrink: 1 },
  account: { minHeight: 44, justifyContent: 'center', borderRadius: 999, backgroundColor: colors.ink, paddingHorizontal: 16 },
  accountText: { color: colors.surface, fontSize: 14, fontFamily: fonts.medium },
  title: { flexShrink: 1, fontSize: 24, fontFamily: fonts.display, color: colors.ink },
  card: {
    backgroundColor: colors.surface,
    borderColor: colors.line,
    borderWidth: 1,
    borderRadius: 16,
    padding: 16,
    gap: 12,
  },
  photo: { width: '100%', height: 144, borderRadius: 10, backgroundColor: colors.line },
  heading: { fontSize: 20, fontFamily: fonts.display, color: colors.ink },
  subheading: { fontSize: 16, fontFamily: fonts.bold, color: colors.ink },
  text: { fontSize: 16, lineHeight: 24, fontFamily: fonts.body, color: colors.ink },
  muted: { fontSize: 14, lineHeight: 20, fontFamily: fonts.body, color: colors.muted },
  input: {
    minHeight: 48,
    borderColor: colors.lineStrong,
    borderWidth: 1,
    borderRadius: 10,
    paddingHorizontal: 12,
    fontSize: 16,
    fontFamily: fonts.body,
    color: colors.ink,
    backgroundColor: colors.surface,
  },
  button: {
    minHeight: 48,
    borderRadius: 999,
    borderWidth: 1.5,
    borderColor: colors.accent,
    backgroundColor: colors.accent,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 20,
    paddingVertical: 8,
  },
  secondary: { borderColor: colors.lineStrong, backgroundColor: colors.surface },
  pressed: { opacity: 0.8 },
  buttonText: { color: colors.surface, fontSize: 16, fontFamily: fonts.bold, textAlign: 'center' },
  disabled: { opacity: 0.45 },
  stack: { gap: 12, marginTop: 12 },
  preview: { width: '100%', height: 240 },
  media: { width: '100%', aspectRatio: 4 / 3, borderRadius: 10, borderWidth: 1, borderColor: colors.line, backgroundColor: colors.mat },
  hidden: { display: 'none' },
  avatar: { width: 40, height: 40, borderRadius: 20, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.mat },
  avatarText: { fontSize: 16, fontFamily: fonts.bold, color: colors.ink },
  voteBar: { flexDirection: 'row', height: 16, borderRadius: 4, overflow: 'hidden', backgroundColor: colors.bg },
  count: { minWidth: 48, alignItems: 'center' },
  countNumber: { fontSize: 24, fontFamily: fonts.display, color: colors.ink },
  person: { flexDirection: 'row', gap: 12, alignItems: 'center' },
  profile: { padding: 12, gap: 4, borderRadius: 16, borderWidth: 1, borderColor: colors.line, backgroundColor: colors.surface },
  price: { fontSize: 24, fontFamily: fonts.display, color: colors.ink },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  row: { flexDirection: 'row', gap: 16, alignItems: 'flex-start', minHeight: 64, paddingVertical: 12, borderTopWidth: 1, borderTopColor: colors.line },
  grow: { flex: 1, gap: 2 },
  tile: { padding: 8, gap: 12, borderRadius: 16, borderWidth: 1, borderColor: colors.line },
  tileBody: { flexDirection: 'row', gap: 12, alignItems: 'flex-start', paddingHorizontal: 4, paddingBottom: 4 },
  date: { width: 56, alignItems: 'center', paddingVertical: 8, borderRadius: 10, backgroundColor: colors.ink },
  dateDay: { fontSize: 24, lineHeight: 28, fontFamily: fonts.display, color: colors.surface },
  dateMonth: { fontSize: 12, fontFamily: fonts.bold, color: colors.onInk },
  stage: { borderRadius: 17, padding: 10, gap: 12, borderWidth: 1, borderColor: colors.line, backgroundColor: colors.surface },
  bike: { width: '100%', aspectRatio: 4 / 3, borderRadius: 10, backgroundColor: colors.mat },
  arrows: { flexDirection: 'row', justifyContent: 'center', gap: 32 },
  arrow: { width: 48, height: 48, borderRadius: 24, alignItems: 'center', justifyContent: 'center', borderWidth: 1, borderColor: colors.lineStrong, backgroundColor: colors.surface },
  panel: { padding: 6, gap: 12 },
  specs: { flexDirection: 'row', flexWrap: 'wrap', rowGap: 12 },
  spec: { width: '50%', paddingRight: 8 },
  tabBar: {
    flexDirection: 'row',
    backgroundColor: colors.surface,
    borderTopColor: colors.line,
    borderTopWidth: 1,
    paddingBottom: Platform.OS === 'ios' ? 24 : 0,
  },
  tab: { flex: 1, minHeight: 60, alignItems: 'center', justifyContent: 'center', gap: 2, borderTopWidth: 3, borderTopColor: 'transparent' },
  tabSelected: { borderTopColor: colors.accent, backgroundColor: colors.accentSoft },
  tabText: { fontSize: 11, fontFamily: fonts.medium, color: colors.muted },
  tabActive: { color: colors.ink, fontFamily: fonts.bold },
});
