type OrgRef = { id: number; type: string; name: string };

export type ElectionPosition = {
  id: number;
  position: { id: number; name: string };
  state: string | null;
  method: string | null;
  winner: { candidate_id: number; name: string } | null;
  consensus_note: string | null;
};

export type Election = {
  id: number;
  forum: "munas" | "musda";
  status: string;
  organization: OrgRef;
  target_term: { name: string; starts_on: string; ends_on: string };
  previous_election_id: number | null;
  follow_up_ids: number[];
  registration_opens_at: string;
  registration_closes_at: string;
  voting_starts_at: string;
  voting_ends_at: string;
  on_hold: boolean;
  dispute_closes_at: string | null;
  minutes: string | null;
  positions: ElectionPosition[];
  committee: { name: string; role: string }[];
  voter_count: number | null;
  voted_count: number | null;
  sudah_memilih: number[] | null;
  can_form_committee: boolean;
  can_delete: boolean;
  can_open_registration: boolean;
  can_nominate: boolean;
  can_handover_to_committee: boolean;
  can_open_voting: boolean;
  can_vote: boolean;
  can_close_voting: boolean;
  can_settle: boolean;
  can_follow_up: boolean;
  can_ratify: boolean;
  can_handover_to_board: boolean;
  can_resume: boolean;
};

export type Candidate = {
  id: number;
  position: { id: number; name: string };
  name: string;
  chapter: OrgRef;
  vision: string;
  mission: string;
  status: string;
  screening_status: string;
  screening_note: string | null;
  consent: string;
  can_consent: boolean;
  can_screen: boolean;
};

export type Voters = {
  data: { chapter: OrgRef; head_name: string }[];
  meta: { excluded: { chapter: { id: number; name: string }; reason: string }[] };
};

export type Handover = { id: number; type: string; from_name: string; to_name: string; handed_on: string; minutes: string };

export type Results = {
  positions: (ElectionPosition & { candidates: { candidate_id: number; name: string; votes: number }[] })[];
  choices: { chapter: { id: number; name: string }; position_id: number; candidate_id: number }[] | null;
};

export const ELECTION_STATUS: Record<string, string> = {
  draf: "Draf",
  pendaftaran: "Pendaftaran kandidat",
  voting: "Pemungutan suara",
  selesai: "Pemungutan ditutup",
  disahkan: "Disahkan",
};

export const POSITION_STATE: Record<string, string> = {
  menunggu: "Menunggu",
  ditetapkan: "Terpilih",
  menunggu_mufakat: "Menunggu mufakat",
  mufakat_gagal: "Mufakat gagal",
  diteruskan: "Diteruskan ke pemilihan lanjutan",
  diulang: "Diulang karena sengketa",
};

export const SCREENING: Record<string, string> = { menunggu: "Belum diperiksa", lolos: "Lolos", tidak_lolos: "Tidak lolos" };

/** Jam dari server sudah WIB. */
export const jam = (iso: string) => `${iso.slice(0, 10)} ${iso.slice(11, 16)} WIB`;

/** Isian datetime-local tidak membawa zona waktu; layar ini memakai WIB. */
export const keWib = (value: FormDataEntryValue | null) => (value ? `${value}:00+07:00` : undefined);
