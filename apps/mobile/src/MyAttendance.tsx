import { Text, View } from 'react-native';
import QRCode from 'react-native-qrcode-svg';

import { ATTEND_STATUS, type MyRegistration } from './event-api';
import { styles } from './ui';

/** Bukti daftar hadir milik peserta. Bukan tiket berbayar. */
export function Attendance({ registration }: { registration: MyRegistration }) {
  return (
    <View style={{ gap: 12, alignItems: 'center' }}>
      <Text style={styles.subheading}>{ATTEND_STATUS[registration.status]}</Text>
      <Text style={styles.muted}>Tunjukkan QR ini saat datang. Ini bukan tiket berbayar.</Text>
      {registration.qr && (
        <>
          <View accessibilityLabel="QR kehadiran" style={{ padding: 16, backgroundColor: '#FFFFFF' }}>
            <QRCode value={registration.qr} size={220} />
          </View>
          <Text style={styles.muted} selectable>
            {registration.qr}
          </Text>
        </>
      )}
    </View>
  );
}
