import type { ReactNode } from 'react';
import { Platform, Pressable, StatusBar, StyleSheet, Text, View } from 'react-native';

// Bagian tampilan yang dipakai bersama layar pembuktian.
export function Card({ title, children }: { title: string; children: ReactNode }) {
  return (
    <View style={styles.card}>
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

export const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: '#F7F7F5' },
  content: { padding: 16, paddingTop: (StatusBar.currentHeight ?? 44) + 16, gap: 24 },
  header: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 12 },
  account: { minHeight: 44, justifyContent: 'center', borderRadius: 999, backgroundColor: '#EEF0FB', paddingHorizontal: 16 },
  accountText: { color: '#4A56C4', fontSize: 14, fontWeight: '700' },
  title: { flexShrink: 1, fontSize: 22, fontWeight: '700', color: '#171717' },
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
    backgroundColor: '#4A56C4',
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 20,
  },
  buttonText: { color: '#FFFFFF', fontSize: 15, fontWeight: '600' },
  disabled: { opacity: 0.5 },
  stack: { gap: 12, marginTop: 12 },
  preview: { width: '100%', height: 240 },
  hidden: { display: 'none' },
  tabBar: {
    flexDirection: 'row',
    backgroundColor: '#FFFFFF',
    borderTopColor: '#E5E7EB',
    borderTopWidth: 1,
    paddingBottom: Platform.OS === 'ios' ? 24 : 0,
  },
  tab: { flex: 1, minHeight: 56, alignItems: 'center', justifyContent: 'center' },
  tabText: { fontSize: 11, color: '#6B7280' },
  tabActive: { color: '#4A56C4', fontWeight: '700' },
});
