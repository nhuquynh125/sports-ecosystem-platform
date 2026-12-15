// Football Manager Lite — shared types, formation geometry and API client.

export const POSITIONS = ['GK', 'CB', 'LB', 'RB', 'CDM', 'CM', 'CAM', 'LW', 'RW', 'ST'] as const;
export type Position = (typeof POSITIONS)[number];
export type FormationName = '4-3-3' | '4-4-2' | '3-5-2';
export const FORMATION_NAMES: FormationName[] = ['4-3-3', '4-4-2', '3-5-2'];

export interface ClubSummary {
  id: number;
  owner_id: number;
  name: string;
  short_name: string;
  formation: FormationName;
  tactical_style: string;
  players_count: number;
  avg_overall: number | null;
  is_owner: boolean;
}

export interface ClubPlayer {
  id: number;
  club_id: number;
  user_id: number | null;
  name: string;
  jersey_number: number;
  position: Position;
  pace: number;
  shooting: number;
  passing: number;
  defending: number;
  physical: number;
  overall_rating: number;
}

export interface Lineup {
  id: number;
  club_id: number;
  name: string;
  formation: FormationName;
  slots: Record<string, number | null>;
  is_active: boolean;
  created_at: string;
}

export interface ClubDetail extends ClubSummary {
  players: ClubPlayer[];
  active_lineup: Lineup | null;
}

export interface ImportableTeam {
  id: number;
  name: string;
  members_count: number;
}

export interface PitchSlot {
  role: Position;
  x: number; // % from left
  y: number; // % from top (attack at the top, goalkeeper at the bottom)
}

// Slot order MUST match backend App\Support\Fm\Formations::SLOTS.
export const FORMATIONS: Record<FormationName, PitchSlot[]> = {
  '4-3-3': [
    { role: 'GK', x: 50, y: 89 },
    { role: 'LB', x: 14, y: 70 }, { role: 'CB', x: 38, y: 74 }, { role: 'CB', x: 62, y: 74 }, { role: 'RB', x: 86, y: 70 },
    { role: 'CM', x: 27, y: 50 }, { role: 'CDM', x: 50, y: 57 }, { role: 'CM', x: 73, y: 50 },
    { role: 'LW', x: 17, y: 22 }, { role: 'ST', x: 50, y: 15 }, { role: 'RW', x: 83, y: 22 },
  ],
  '4-4-2': [
    { role: 'GK', x: 50, y: 89 },
    { role: 'LB', x: 14, y: 70 }, { role: 'CB', x: 38, y: 74 }, { role: 'CB', x: 62, y: 74 }, { role: 'RB', x: 86, y: 70 },
    { role: 'LW', x: 14, y: 44 }, { role: 'CM', x: 38, y: 50 }, { role: 'CM', x: 62, y: 50 }, { role: 'RW', x: 86, y: 44 },
    { role: 'ST', x: 38, y: 17 }, { role: 'ST', x: 62, y: 17 },
  ],
  '3-5-2': [
    { role: 'GK', x: 50, y: 89 },
    { role: 'CB', x: 25, y: 73 }, { role: 'CB', x: 50, y: 76 }, { role: 'CB', x: 75, y: 73 },
    { role: 'LB', x: 9, y: 47 }, { role: 'CM', x: 30, y: 48 }, { role: 'CDM', x: 50, y: 58 }, { role: 'CM', x: 70, y: 48 }, { role: 'RB', x: 91, y: 47 },
    { role: 'ST', x: 38, y: 17 }, { role: 'ST', x: 62, y: 17 },
  ],
};

export type Slots = (number | null)[]; // always length 11

export const emptySlots = (): Slots => Array<number | null>(11).fill(null);

export function slotsFromRecord(rec: Record<string, number | null> | null | undefined): Slots {
  const out = emptySlots();
  if (!rec) return out;
  for (let i = 0; i < 11; i++) out[i] = rec[String(i)] ?? null;
  return out;
}

export function slotsToRecord(slots: Slots): Record<string, number | null> {
  const rec: Record<string, number | null> = {};
  slots.forEach((id, i) => (rec[String(i)] = id));
  return rec;
}

/** Same greedy best-XI as the backend seeder. */
export function autoFill(players: ClubPlayer[], formation: FormationName): Slots {
  const pool = [...players].sort((a, b) => b.overall_rating - a.overall_rating);
  const used = new Set<number>();
  return FORMATIONS[formation].map((slot) => {
    const pick = pool.find((p) => !used.has(p.id) && p.position === slot.role) ?? pool.find((p) => !used.has(p.id));
    if (pick) used.add(pick.id);
    return pick ? pick.id : null;
  });
}

// ---- API client -----------------------------------------------------------------------
// Adapt TOKEN_KEY / BASE if the rest of the app authenticates differently.
const BASE = (import.meta.env.VITE_API_URL as string | undefined) ?? '/api/v1';
const TOKEN_KEY = 'token';

export class ApiError extends Error {
  status: number;
  constructor(message: string, status: number) {
    super(message);
    this.status = status;
  }
}

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  const token = localStorage.getItem(TOKEN_KEY);
  const res = await fetch(`${BASE}${path}`, {
    method,
    headers: {
      Accept: 'application/json',
      ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(json.detail ?? json.message ?? `Request failed (${res.status})`, res.status);
  return json.data as T;
}

export type PlayerInput = Pick<
  ClubPlayer,
  'name' | 'jersey_number' | 'position' | 'pace' | 'shooting' | 'passing' | 'defending' | 'physical'
>;

export const fmApi = {
  clubs: () => request<ClubSummary[]>('GET', '/fm/clubs'),
  club: (id: number) => request<ClubDetail>('GET', `/fm/clubs/${id}`),
  createClub: (b: { name: string; short_name: string; formation: FormationName }) =>
    request<ClubSummary>('POST', '/fm/clubs', b),
  addPlayer: (clubId: number, b: PlayerInput) => request<ClubPlayer>('POST', `/fm/clubs/${clubId}/players`, b),
  updatePlayer: (id: number, b: Partial<PlayerInput>) => request<ClubPlayer>('PATCH', `/fm/players/${id}`, b),
  deletePlayer: (id: number) => request<{ deleted: boolean }>('DELETE', `/fm/players/${id}`),
  teams: () => request<ImportableTeam[]>('GET', '/fm/importable-teams'),
  importTeam: (clubId: number, teamId: number) =>
    request<{ imported: number; skipped: number }>('POST', `/fm/clubs/${clubId}/import-team/${teamId}`),
  lineups: (clubId: number) => request<Lineup[]>('GET', `/fm/clubs/${clubId}/lineups`),
  saveLineup: (clubId: number, b: { name: string; formation: FormationName; slots: Record<string, number | null> }) =>
    request<Lineup>('POST', `/fm/clubs/${clubId}/lineups`, { ...b, is_active: true }),
};
