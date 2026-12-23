// Bentuk jawaban API tiket. Harga, kuota, batas bayar, dan tombol dihitung server.
import type { EventSummary } from './event-api';

export type TicketType = {
  id: number;
  name: string;
  price: number;
  remaining: number;
  payment_hours: number;
  on_sale: boolean;
};

export type TicketTypes = { data: TicketType[]; approved: boolean; refund_policy: string };

export type Ticket = {
  id: number;
  event: EventSummary;
  type: string;
  attendee_name: string;
  price: number;
  status: string;
  pay_before: string;
  qr: string | null;
  invoice: { id: number; number: string; payment_pending: boolean; rejection_reason: string | null };
  refund_policy: string;
  can_cancel: boolean;
  can_pay: boolean;
  can_send_late_payment: boolean;
};

export const TICKET_STATUS: Record<string, string> = {
  menunggu_bayar: 'Menunggu bayar',
  lunas: 'Lunas',
  hadir: 'Hadir',
  batal: 'Batal',
  dikembalikan: 'Uang dikembalikan',
};
