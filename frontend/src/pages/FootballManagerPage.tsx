import { useCallback, useEffect, useMemo, useState, type DragEvent, type ReactNode } from 'react';
import { AssistantCoachPanel } from '@/components/AssistantCoachPanel';
import { MatchSimulatorPanel } from '@/components/MatchSimulatorPanel';
import {
  FORMATIONS,
  FORMATION_NAMES,
  POSITIONS,
  autoFill,
  emptySlots,
  fmApi,
  slotsFromRecord,
  slotsToRecord,
  type ClubDetail,
  type ClubPlayer,
  type ClubSummary,
  type FormationName,
  type ImportableTeam,
  type Lineup,
  type PlayerInput,
  type Position,
  type Slots,
} from '@/lib/fm';

// ---------------------------------------------------------------------------------------
// Small presentational helpers
// ---------------------------------------------------------------------------------------

function ovrClass(ovr: number): string {
  if (ovr >= 80) return 'bg-emerald-500 text-white';
  if (ovr >= 70) return 'bg-lime-500 text-white';
  if (ovr >= 60) return 'bg-amber-400 text-slate-900';
  return 'bg-rose-500 text-white';
}

function OvrBadge({ value }: { value: number }) {
  return (
    <span className={`inline-flex h-7 min-w-[2rem] items-center justify-center rounded-md px-1.5 text-sm font-bold ${ovrClass(value)}`}>
      {value}
    </span>
  );
}

function Modal({ title, onClose, children }: { title: string; onClose: () => void; children: ReactNode }) {
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" onClick={onClose}>
      <div
        role="dialog"
        aria-modal="true"
        aria-label={title}
        className="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-5 shadow-xl dark:bg-slate-900"
        onClick={(e) => e.stopPropagation()}
      >
        <div className="mb-4 flex items-center justify-between">
          <h3 className="text-lg font-semibold">{title}</h3>
          <button type="button" onClick={onClose} aria-label="Close" className="rounded px-2 py-1 text-xl leading-none hover:bg-slate-100 dark:hover:bg-slate-800">
            Ã—
          </button>
        </div>
        {children}
      </div>
    </div>
  );
}

const inputCls =
  'w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800';
const btnCls =
  'rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50';
const btnGhost =
  'rounded-md border border-slate-300 px-3 py-1.5 text-sm font-medium hover:bg-slate-100 disabled:opacity-50 dark:border-slate-700 dark:hover:bg-slate-800';

// ---------------------------------------------------------------------------------------
// Player form (add / edit)
// ---------------------------------------------------------------------------------------

const STAT_KEYS = [
  ['pace', 'PAC'],
  ['shooting', 'SHO'],
  ['passing', 'PAS'],
  ['defending', 'DEF'],
  ['physical', 'PHY'],
] as const;

function PlayerForm({
  initial,
  onSubmit,
  onCancel,
}: {
  initial: ClubPlayer | null;
  onSubmit: (input: PlayerInput) => Promise<void>;
  onCancel: () => void;
}) {
  const [form, setForm] = useState<PlayerInput>({
    name: initial?.name ?? '',
    jersey_number: initial?.jersey_number ?? 1,
    position: initial?.position ?? 'CM',
    pace: initial?.pace ?? 60,
    shooting: initial?.shooting ?? 60,
    passing: initial?.passing ?? 60,
    defending: initial?.defending ?? 60,
    physical: initial?.physical ?? 60,
  });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async () => {
    setBusy(true);
    setError(null);
    try {
      await onSubmit(form);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Something went wrong');
      setBusy(false);
    }
  };

  return (
    <div className="space-y-3">
      <label className="block text-sm">
        Name
        <input className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
      </label>
      <div className="grid grid-cols-2 gap-3">
        <label className="block text-sm">
          Jersey #
          <input
            type="number"
            min={1}
            max={99}
            className={inputCls}
            value={form.jersey_number}
            onChange={(e) => setForm({ ...form, jersey_number: Number(e.target.value) })}
          />
        </label>
        <label className="block text-sm">
          Position
          <select className={inputCls} value={form.position} onChange={(e) => setForm({ ...form, position: e.target.value as Position })}>
            {POSITIONS.map((p) => (
              <option key={p}>{p}</option>
            ))}
          </select>
        </label>
      </div>
      <div className="grid grid-cols-5 gap-2">
        {STAT_KEYS.map(([key, label]) => (
          <label key={key} className="block text-xs font-medium">
            {label}
            <input
              type="number"
              min={1}
              max={99}
              className={inputCls}
              value={form[key]}
              onChange={(e) => setForm({ ...form, [key]: Number(e.target.value) })}
            />
          </label>
        ))}
      </div>
      <p className="text-xs text-slate-500">Overall rating is calculated automatically from position and attributes.</p>
      {error && <p className="text-sm text-rose-600">{error}</p>}
      <div className="flex justify-end gap-2">
        <button type="button" className={btnGhost} onClick={onCancel}>
          Cancel
        </button>
        <button type="button" className={btnCls} disabled={busy || !form.name.trim()} onClick={submit}>
          {initial ? 'Save changes' : 'Add player'}
        </button>
      </div>
    </div>
  );
}

// ---------------------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------------------

export default function FootballManagerPage() {
  const [clubs, setClubs] = useState<ClubSummary[]>([]);
  const [clubId, setClubId] = useState<number | null>(null);
  const [club, setClub] = useState<ClubDetail | null>(null);
  const [lineups, setLineups] = useState<Lineup[]>([]);

  const [formation, setFormation] = useState<FormationName>('4-3-3');
  const [slots, setSlots] = useState<Slots>(emptySlots());
  const [lineupName, setLineupName] = useState('Matchday XI');

  const [selectedPlayer, setSelectedPlayer] = useState<number | null>(null);
  const [selectedSlot, setSelectedSlot] = useState<number | null>(null);
  const [dragOverSlot, setDragOverSlot] = useState<number | null>(null);
  const [dragOverBench, setDragOverBench] = useState(false);

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null);

  const [playerModal, setPlayerModal] = useState<{ open: boolean; editing: ClubPlayer | null }>({ open: false, editing: null });
  const [importOpen, setImportOpen] = useState(false);
  const [teams, setTeams] = useState<ImportableTeam[]>([]);
  const [importing, setImporting] = useState<number | null>(null);
  const [newClubOpen, setNewClubOpen] = useState(false);
  const [newClub, setNewClub] = useState<{ name: string; short_name: string; formation: FormationName }>({
    name: '',
    short_name: '',
    formation: '4-3-3',
  });
  const [activeTab, setActiveTab] = useState<'tactics' | 'simulator'>('tactics');

  const canEdit = club?.is_owner ?? false;
  const players = useMemo(() => club?.players ?? [], [club]);
  const byId = useMemo(() => new Map(players.map((p) => [p.id, p])), [players]);
  const benchPlayers = useMemo(() => players.filter((p) => !slots.includes(p.id)), [players, slots]);
  const slotDefs = FORMATIONS[formation];

  const fail = (e: unknown) => setMessage({ kind: 'err', text: e instanceof Error ? e.message : 'Something went wrong' });
  const ok = (text: string) => setMessage({ kind: 'ok', text });

  const lineupOvr = useMemo(() => {
    const filled = slots.map((id) => (id ? byId.get(id) : undefined)).filter((p): p is ClubPlayer => !!p);
    if (filled.length === 0) return null;
    return Math.round(filled.reduce((s, p) => s + p.overall_rating, 0) / filled.length);
  }, [slots, byId]);

  // ---- data loading ----
  const loadClubs = useCallback(async (selectId?: number) => {
    try {
      const list = await fmApi.clubs();
      setClubs(list);
      const next = selectId ?? list[0]?.id ?? null;
      setClubId(next);
      if (next === null) setLoading(false);
    } catch (e) {
      fail(e);
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const list = await fmApi.clubs();
        if (cancelled) return;
        setClubs(list);
        const next = list[0]?.id ?? null;
        setClubId(next);
        if (next === null) setLoading(false);
      } catch (e) {
        if (!cancelled) {
          fail(e);
          setLoading(false);
        }
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    if (clubId === null) return;
    let cancelled = false;
    void (async () => {
      try {
        const [detail, lus] = await Promise.all([fmApi.club(clubId), fmApi.lineups(clubId)]);
        if (cancelled) return;
        setClub(detail);
        setLineups(lus);
        setSelectedPlayer(null);
        setSelectedSlot(null);
        const active = detail.active_lineup ?? lus.find((l) => l.is_active) ?? null;
        if (active) {
          setFormation(active.formation);
          setSlots(slotsFromRecord(active.slots));
          setLineupName(active.name);
        } else {
          setFormation(detail.formation);
          setSlots(emptySlots());
          setLineupName('Matchday XI');
        }
      } catch (e) {
        if (!cancelled) fail(e);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [clubId]);

  // ---- lineup editing ----
  const assign = (slotIdx: number, playerId: number) => {
    if (!canEdit) return;
    setSlots((prev) => {
      const next = [...prev];
      const from = next.indexOf(playerId);
      const displaced = next[slotIdx];
      if (from !== -1) next[from] = displaced; // swap when dragging between pitch slots
      next[slotIdx] = playerId;
      return next;
    });
    setSelectedPlayer(null);
    setSelectedSlot(null);
  };

  const clearSlot = (slotIdx: number) => {
    if (!canEdit) return;
    setSlots((prev) => prev.map((id, i) => (i === slotIdx ? null : id)));
    setSelectedSlot(null);
  };

  const onPlayerDragStart = (e: DragEvent, playerId: number) => {
    e.dataTransfer.setData('text/plain', String(playerId));
    e.dataTransfer.effectAllowed = 'move';
  };

  const onSlotDrop = (e: DragEvent, slotIdx: number) => {
    e.preventDefault();
    setDragOverSlot(null);
    const id = Number(e.dataTransfer.getData('text/plain'));
    if (id && byId.has(id)) assign(slotIdx, id);
  };

  const onBenchDrop = (e: DragEvent) => {
    e.preventDefault();
    setDragOverBench(false);
    if (!canEdit) return;
    const id = Number(e.dataTransfer.getData('text/plain'));
    if (id) setSlots((prev) => prev.map((s) => (s === id ? null : s)));
  };

  // click-to-assign fallback (also keyboard accessible: slots and cards are real buttons)
  const clickBenchPlayer = (id: number) => {
    if (!canEdit) return;
    if (selectedSlot !== null) assign(selectedSlot, id);
    else setSelectedPlayer((cur) => (cur === id ? null : id));
  };

  const clickSlot = (idx: number) => {
    if (!canEdit) return;
    if (selectedPlayer !== null) assign(idx, selectedPlayer);
    else setSelectedSlot((cur) => (cur === idx ? null : idx));
  };

  const saveLineup = async () => {
    if (!club) return;
    setSaving(true);
    try {
      await fmApi.saveLineup(club.id, { name: lineupName.trim() || 'Lineup', formation, slots: slotsToRecord(slots) });
      setLineups(await fmApi.lineups(club.id));
      ok('Lineup saved and set as active.');
    } catch (e) {
      fail(e);
    } finally {
      setSaving(false);
    }
  };

  const loadSavedLineup = (id: number) => {
    const l = lineups.find((x) => x.id === id);
    if (!l) return;
    setFormation(l.formation);
    setSlots(slotsFromRecord(l.slots));
    setLineupName(l.name);
  };

  // ---- roster actions ----
  const submitPlayer = async (input: PlayerInput) => {
    if (!club) return;
    if (playerModal.editing) await fmApi.updatePlayer(playerModal.editing.id, input);
    else await fmApi.addPlayer(club.id, input);
    setPlayerModal({ open: false, editing: null });
    await loadClubKeepingPitch(club.id);
    ok(playerModal.editing ? 'Player updated.' : 'Player added.');
  };

  /** Refresh roster data without throwing away unsaved pitch changes. */
  const loadClubKeepingPitch = async (id: number) => {
    const [detail, list] = await Promise.all([fmApi.club(id), fmApi.clubs()]);
    setClub(detail);
    setClubs(list);
    const alive = new Set(detail.players.map((p) => p.id));
    setSlots((prev) => prev.map((s) => (s !== null && alive.has(s) ? s : null)));
  };

  const removePlayer = async (p: ClubPlayer) => {
    if (!club || !window.confirm(`Remove ${p.name} from the squad?`)) return;
    try {
      await fmApi.deletePlayer(p.id);
      await loadClubKeepingPitch(club.id);
      ok(`${p.name} removed.`);
    } catch (e) {
      fail(e);
    }
  };

  const openImport = async () => {
    setImportOpen(true);
    try {
      setTeams(await fmApi.teams());
    } catch (e) {
      fail(e);
    }
  };

  const doImport = async (team: ImportableTeam) => {
    if (!club) return;
    setImporting(team.id);
    try {
      const r = await fmApi.importTeam(club.id, team.id);
      await loadClubKeepingPitch(club.id);
      ok(`Imported ${r.imported} player(s) from ${team.name}${r.skipped ? `, ${r.skipped} skipped` : ''}.`);
      setImportOpen(false);
    } catch (e) {
      fail(e);
    } finally {
      setImporting(null);
    }
  };

  const createClub = async () => {
    try {
      const c = await fmApi.createClub(newClub);
      setNewClubOpen(false);
      setNewClub({ name: '', short_name: '', formation: '4-3-3' });
      await loadClubs(c.id);
      ok('Club created. Add players or import a SportArena team.');
    } catch (e) {
      fail(e);
    }
  };

  // ---- render ----
  // Plain render function (not a component) so chips are not remounted mid-drag.
  const renderChip = (p: ClubPlayer) => (
    <button
      key={p.id}
      type="button"
      draggable={canEdit}
      onDragStart={(e) => onPlayerDragStart(e, p.id)}
      onClick={() => clickBenchPlayer(p.id)}
      aria-pressed={selectedPlayer === p.id}
      className={`flex items-center gap-2 rounded-lg border px-2 py-1.5 text-left text-sm transition ${
        selectedPlayer === p.id
          ? 'border-emerald-500 bg-emerald-50 ring-2 ring-emerald-400 dark:bg-emerald-950'
          : 'border-slate-200 bg-white hover:border-emerald-400 dark:border-slate-700 dark:bg-slate-800'
      } ${canEdit ? 'cursor-grab active:cursor-grabbing' : 'cursor-default'}`}
    >
      <OvrBadge value={p.overall_rating} />
      <span className="min-w-0">
        <span className="block truncate font-medium">
          {p.jersey_number}. {p.name}
        </span>
        <span className="text-xs text-slate-500">{p.position}</span>
      </span>
    </button>
  );

  return (
    <div className="mx-auto max-w-7xl space-y-6 p-4">
      <header className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Football Manager Lite</h1>
          <p className="text-sm text-slate-500">Build your squad and set your starting XI.</p>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <label className="text-sm">
            <span className="sr-only">Club</span>
            <select
              className={inputCls}
              value={clubId ?? ''}
              onChange={(e) => {
                setLoading(true);
                setSelectedPlayer(null);
                setSelectedSlot(null);
                setClubId(Number(e.target.value));
              }}
              disabled={clubs.length === 0}
            >
              {clubs.length === 0 && <option value="">No clubs yet</option>}
              {clubs.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name} ({c.short_name}){c.is_owner ? '' : ' Â· view only'}
                </option>
              ))}
            </select>
          </label>
          <button type="button" className={btnGhost} onClick={() => setNewClubOpen(true)}>
            + New club
          </button>
        </div>
      </header>

      <div role="tablist" aria-label="Football Manager sections" className="flex flex-wrap gap-2 border-b border-slate-200 pb-2 dark:border-slate-700">
        <button
          type="button"
          role="tab"
          aria-selected={activeTab === 'tactics'}
          onClick={() => setActiveTab('tactics')}
          className={`rounded-md px-3.5 py-1.5 text-sm font-medium transition ${
            activeTab === 'tactics'
              ? 'bg-emerald-600 text-white'
              : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800'
          }`}
        >
          Squad &amp; Assistant Coach
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={activeTab === 'simulator'}
          onClick={() => setActiveTab('simulator')}
          className={`rounded-md px-3.5 py-1.5 text-sm font-medium transition ${
            activeTab === 'simulator'
              ? 'bg-emerald-600 text-white'
              : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800'
          }`}
        >
          Match Simulator
        </button>
      </div>

      {message && (
        <div
          role="status"
          className={`flex items-start justify-between rounded-md px-3 py-2 text-sm ${
            message.kind === 'ok' ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200' : 'bg-rose-50 text-rose-800 dark:bg-rose-950 dark:text-rose-200'
          }`}
        >
          <span>{message.text}</span>
          <button type="button" aria-label="Dismiss" className="ml-3" onClick={() => setMessage(null)}>
            Ã—
          </button>
        </div>
      )}

      {loading && <p className="text-sm text-slate-500">Loadingâ€¦</p>}

      {!loading && !club && activeTab === 'tactics' && (
        <div className="rounded-xl border border-dashed p-8 text-center text-slate-500">Create a club to get started.</div>
      )}

      {!loading && activeTab === 'simulator' && (
        <MatchSimulatorPanel clubs={clubs} defaultHomeClubId={clubId} />
      )}

      {club && activeTab === 'tactics' && (
        <>
          {!canEdit && (
            <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950 dark:text-amber-200">
              You are viewing another manager&apos;s club. Editing is disabled.
            </p>
          )}

          {/* ===== Pitch builder ===== */}
          <section className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
            <div className="space-y-3">
              <div className="flex flex-wrap items-center gap-2">
                <div role="group" aria-label="Formation" className="inline-flex overflow-hidden rounded-md border border-slate-300 dark:border-slate-700">
                  {FORMATION_NAMES.map((f) => (
                    <button
                      key={f}
                      type="button"
                      aria-pressed={formation === f}
                      disabled={!canEdit}
                      onClick={() => setFormation(f)}
                      className={`px-3 py-1.5 text-sm font-medium ${formation === f ? 'bg-emerald-600 text-white' : 'hover:bg-slate-100 dark:hover:bg-slate-800'}`}
                    >
                      {f}
                    </button>
                  ))}
                </div>
                <button type="button" className={btnGhost} disabled={!canEdit || players.length === 0} onClick={() => setSlots(autoFill(players, formation))}>
                  Auto-fill best XI
                </button>
                <button type="button" className={btnGhost} disabled={!canEdit} onClick={() => setSlots(emptySlots())}>
                  Clear
                </button>
                <span className="ml-auto text-sm text-slate-500">
                  Starting XI: {slots.filter(Boolean).length}/11{lineupOvr !== null && <> Â· Team OVR <strong>{lineupOvr}</strong></>}
                </span>
              </div>

              {/* Pitch */}
              <div
                className="relative mx-auto aspect-[68/90] w-full max-w-[560px] overflow-hidden rounded-xl border-4 border-white bg-gradient-to-b from-green-600 to-green-700 shadow-inner"
                aria-label={`Football pitch, ${formation} formation`}
              >
                <div className="pointer-events-none absolute inset-3 rounded border-2 border-white/60" />
                <div className="pointer-events-none absolute left-3 right-3 top-1/2 border-t-2 border-white/60" />
                <div className="pointer-events-none absolute left-1/2 top-1/2 h-24 w-24 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white/60" />
                <div className="pointer-events-none absolute left-1/2 top-3 h-[14%] w-[44%] -translate-x-1/2 border-2 border-t-0 border-white/60" />
                <div className="pointer-events-none absolute bottom-3 left-1/2 h-[14%] w-[44%] -translate-x-1/2 border-2 border-b-0 border-white/60" />

                {slotDefs.map((def, idx) => {
                  const pid = slots[idx];
                  const p = pid ? byId.get(pid) : undefined;
                  const mismatch = p && p.position !== def.role;
                  const isSel = selectedSlot === idx;
                  return (
                    <div
                      key={idx}
                      className="absolute -translate-x-1/2 -translate-y-1/2"
                      style={{ left: `${def.x}%`, top: `${def.y}%` }}
                    >
                      <button
                        type="button"
                        data-slot={idx}
                        draggable={canEdit && !!p}
                        onDragStart={(e) => p && onPlayerDragStart(e, p.id)}
                        onDragOver={(e) => {
                          if (!canEdit) return;
                          e.preventDefault();
                          setDragOverSlot(idx);
                        }}
                        onDragLeave={() => setDragOverSlot((cur) => (cur === idx ? null : cur))}
                        onDrop={(e) => onSlotDrop(e, idx)}
                        onClick={() => clickSlot(idx)}
                        aria-label={p ? `${def.role} slot: ${p.name}, rated ${p.overall_rating}` : `Empty ${def.role} slot`}
                        className={`flex w-[72px] flex-col items-center rounded-lg px-1 py-1 text-center text-[11px] leading-tight transition sm:w-[84px] ${
                          dragOverSlot === idx || isSel ? 'scale-110 bg-white/40 ring-2 ring-yellow-300' : 'bg-black/25 hover:bg-black/35'
                        } ${mismatch ? 'outline outline-2 outline-amber-300' : ''}`}
                      >
                        {p ? (
                          <>
                            <span className={`mb-0.5 inline-flex h-7 min-w-[1.75rem] items-center justify-center rounded-full px-1 text-xs font-bold ${ovrClass(p.overall_rating)}`}>
                              {p.overall_rating}
                            </span>
                            <span className="w-full truncate font-semibold text-white">{p.name.split(' ').slice(-1)[0]}</span>
                            <span className="text-white/80">{p.position}{mismatch ? ` â†’ ${def.role}` : ''}</span>
                          </>
                        ) : (
                          <>
                            <span className="mb-0.5 inline-flex h-7 w-7 items-center justify-center rounded-full border-2 border-dashed border-white/70 text-white/70">+</span>
                            <span className="font-semibold text-white/90">{def.role}</span>
                          </>
                        )}
                      </button>
                      {p && canEdit && isSel && (
                        <button
                          type="button"
                          onClick={() => clearSlot(idx)}
                          className="absolute -right-2 -top-2 flex h-5 w-5 items-center justify-center rounded-full bg-rose-600 text-xs text-white"
                          aria-label={`Remove ${p.name} from pitch`}
                        >
                          Ã—
                        </button>
                      )}
                    </div>
                  );
                })}
              </div>

              <p className="text-center text-xs text-slate-500">
                Drag players onto the pitch, or click a player then a position (or the other way round). Amber outline = playing out of position.
              </p>

              {/* Save / load */}
              <div className="flex flex-wrap items-end gap-2 rounded-lg border border-slate-200 p-3 dark:border-slate-700">
                <label className="min-w-[10rem] flex-1 text-sm">
                  Lineup name
                  <input className={inputCls} value={lineupName} disabled={!canEdit} onChange={(e) => setLineupName(e.target.value)} />
                </label>
                <button type="button" className={btnCls} disabled={!canEdit || saving} onClick={saveLineup}>
                  {saving ? 'Savingâ€¦' : 'Save lineup'}
                </button>
                <label className="min-w-[10rem] flex-1 text-sm">
                  Load saved
                  <select className={inputCls} value="" onChange={(e) => loadSavedLineup(Number(e.target.value))}>
                    <option value="" disabled>
                      {lineups.length ? 'Choose a lineupâ€¦' : 'No saved lineups'}
                    </option>
                    {lineups.map((l) => (
                      <option key={l.id} value={l.id}>
                        {l.name} Â· {l.formation}{l.is_active ? ' (active)' : ''}
                      </option>
                    ))}
                  </select>
                </label>
              </div>
            </div>

            {/* Bench */}
            <aside
              className={`rounded-xl border p-3 transition ${dragOverBench ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-950' : 'border-slate-200 dark:border-slate-700'}`}
              onDragOver={(e) => {
                if (!canEdit) return;
                e.preventDefault();
                setDragOverBench(true);
              }}
              onDragLeave={() => setDragOverBench(false)}
              onDrop={onBenchDrop}
              aria-label="Substitutes bench"
            >
              <h2 className="mb-2 font-semibold">Bench ({benchPlayers.length})</h2>
              {benchPlayers.length === 0 && <p className="text-sm text-slate-500">Everyone is on the pitch. Drop a player here to bench them.</p>}
              <div className="flex max-h-[640px] flex-col gap-1.5 overflow-y-auto pr-1">
                {benchPlayers.map((p) => renderChip(p))}
              </div>
            </aside>
          </section>

          {/* ===== Assistant Coach AI Panel ===== */}
          <AssistantCoachPanel
            clubId={club.id}
            formation={formation}
            slots={slots}
            canEdit={canEdit}
            onApplyFormation={(next) => {
              if (!canEdit) return;
              setFormation(next);
              if (players.length > 0) setSlots(autoFill(players, next));
              ok(`Applied ${next} counter-formation.`);
            }}
          />

          {/* ===== Squad roster ===== */}
          <section className="rounded-xl border border-slate-200 dark:border-slate-700">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 p-3 dark:border-slate-700">
              <h2 className="font-semibold">
                Squad â€” {club.name} <span className="text-sm font-normal text-slate-500">({players.length} players)</span>
              </h2>
              {canEdit && (
                <div className="flex gap-2">
                  <button type="button" className={btnGhost} onClick={openImport}>
                    Import from SportArena Team
                  </button>
                  <button type="button" className={btnCls} onClick={() => setPlayerModal({ open: true, editing: null })}>
                    + Add player
                  </button>
                </div>
              )}
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-xs uppercase text-slate-500 dark:bg-slate-800">
                  <tr>
                    <th className="px-3 py-2 text-left">#</th>
                    <th className="px-3 py-2 text-left">Player</th>
                    <th className="px-3 py-2">POS</th>
                    {['PAC', 'SHO', 'PAS', 'DEF', 'PHY'].map((h) => (
                      <th key={h} className="px-3 py-2">{h}</th>
                    ))}
                    <th className="px-3 py-2">OVR</th>
                    {canEdit && <th className="px-3 py-2" />}
                  </tr>
                </thead>
                <tbody>
                  {players.map((p) => (
                    <tr key={p.id} className="border-t border-slate-100 text-center dark:border-slate-800">
                      <td className="px-3 py-2 text-left font-mono">{p.jersey_number}</td>
                      <td className="px-3 py-2 text-left font-medium">
                        {p.name}
                        {p.user_id && <span className="ml-2 rounded bg-sky-100 px-1.5 py-0.5 text-[10px] font-semibold text-sky-700">SportArena</span>}
                      </td>
                      <td className="px-3 py-2"><span className="rounded bg-slate-200 px-1.5 py-0.5 text-xs font-semibold dark:bg-slate-700">{p.position}</span></td>
                      <td className="px-3 py-2">{p.pace}</td>
                      <td className="px-3 py-2">{p.shooting}</td>
                      <td className="px-3 py-2">{p.passing}</td>
                      <td className="px-3 py-2">{p.defending}</td>
                      <td className="px-3 py-2">{p.physical}</td>
                      <td className="px-3 py-2"><OvrBadge value={p.overall_rating} /></td>
                      {canEdit && (
                        <td className="whitespace-nowrap px-3 py-2 text-right">
                          <button type="button" className="mr-2 text-emerald-700 hover:underline" onClick={() => setPlayerModal({ open: true, editing: p })}>
                            Edit
                          </button>
                          <button type="button" className="text-rose-600 hover:underline" onClick={() => removePlayer(p)}>
                            Remove
                          </button>
                        </td>
                      )}
                    </tr>
                  ))}
                  {players.length === 0 && (
                    <tr>
                      <td colSpan={10} className="px-3 py-8 text-center text-slate-500">
                        No players yet. Add one manually or import a SportArena team.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          </section>
        </>
      )}

      {/* ===== Modals ===== */}
      {playerModal.open && (
        <Modal title={playerModal.editing ? 'Edit player' : 'Add player'} onClose={() => setPlayerModal({ open: false, editing: null })}>
          <PlayerForm initial={playerModal.editing} onSubmit={submitPlayer} onCancel={() => setPlayerModal({ open: false, editing: null })} />
        </Modal>
      )}

      {importOpen && (
        <Modal title="Import from SportArena Team" onClose={() => setImportOpen(false)}>
          <p className="mb-3 text-sm text-slate-500">
            Team members become players with generated ratings. Members already in this club are skipped.
          </p>
          <ul className="divide-y divide-slate-100 dark:divide-slate-800">
            {teams.map((t) => (
              <li key={t.id} className="flex items-center justify-between py-2">
                <span>
                  <span className="font-medium">{t.name}</span>
                  <span className="ml-2 text-sm text-slate-500">{t.members_count} members</span>
                </span>
                <button type="button" className={btnCls} disabled={importing !== null} onClick={() => doImport(t)}>
                  {importing === t.id ? 'Importingâ€¦' : 'Import'}
                </button>
              </li>
            ))}
            {teams.length === 0 && <li className="py-4 text-sm text-slate-500">No teams found.</li>}
          </ul>
        </Modal>
      )}

      {newClubOpen && (
        <Modal title="New club" onClose={() => setNewClubOpen(false)}>
          <div className="space-y-3">
            <label className="block text-sm">
              Club name
              <input className={inputCls} value={newClub.name} onChange={(e) => setNewClub({ ...newClub, name: e.target.value })} />
            </label>
            <div className="grid grid-cols-2 gap-3">
              <label className="block text-sm">
                Short name (2â€“5)
                <input
                  className={inputCls}
                  maxLength={5}
                  value={newClub.short_name}
                  onChange={(e) => setNewClub({ ...newClub, short_name: e.target.value.toUpperCase() })}
                />
              </label>
              <label className="block text-sm">
                Formation
                <select className={inputCls} value={newClub.formation} onChange={(e) => setNewClub({ ...newClub, formation: e.target.value as FormationName })}>
                  {FORMATION_NAMES.map((f) => (
                    <option key={f}>{f}</option>
                  ))}
                </select>
              </label>
            </div>
            <div className="flex justify-end gap-2">
              <button type="button" className={btnGhost} onClick={() => setNewClubOpen(false)}>
                Cancel
              </button>
              <button type="button" className={btnCls} disabled={!newClub.name.trim() || newClub.short_name.length < 2} onClick={createClub}>
                Create club
              </button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  );
}
