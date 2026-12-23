import { TYPE_LABELS, type EventDetail } from "@/lib/events";
import type { Field } from "./parts";

const local = (value?: string) => value?.slice(0, 16);

export function eventFields(event?: EventDetail): Field[] {
  return [
    { name: "type", label: "Jenis", type: "select", options: TYPE_LABELS, value: event?.type },
    { name: "title", label: "Judul", value: event?.title },
    { name: "location", label: "Lokasi", value: event?.location },
    { name: "starts_at", label: "Mulai (WIB)", type: "datetime-local", value: local(event?.starts_at) },
    { name: "ends_at", label: "Selesai (WIB)", type: "datetime-local", value: local(event?.ends_at) },
    { name: "quota", label: "Kuota (kosongkan bila tanpa batas)", type: "number", required: false, value: event?.quota ?? undefined },
    { name: "description", label: "Keterangan", required: false, value: event?.description ?? undefined },
  ];
}
