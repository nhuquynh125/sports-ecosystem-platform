import { useState } from 'react';
import { ArrowLeftRight, Play, Shield, Trophy } from 'lucide-react';
import {
  fmApi,
  type ClubSummary,
  type LineKey,
  type MatchEvent,
  type SimulationResult,
} from '@/lib/fm';

const LINE_KEYS: LineKey[] = ['attack', 'midfield', 'defense', 'goalkeeper'];

function EventBadge({ type }: { type: MatchEvent['type'] }) {
  if (type === 'goal') {
    return (
      <span className="inline-flex rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">
        Goal
      </span>
    );
  }
  if (type === 'save') {
    return (
      <span className="inline-flex rounded bg-sky-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-sky-700 dark:bg-sky-950 dark:text-sky-300">
        Save
      </span>
    );
  }
  return (
    <span className="inline-flex rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-amber-800 dark:bg-amber-950 dark:text-amber-300">
      Yellow
    </span>
  );
}

export function MatchSimulatorPanel({
  clubs,
  defaultHomeClubId,
}: {
  clubs: ClubSummary[];
  defaultHomeClubId: number | null;
}) {
  const [selectedHomeId, setSelectedHomeId] = useState<number | ''>(defaultHomeClubId ?? clubs[0]?.id ?? '');
  const [selectedAwayId, setSelectedAwayId] = useState<number | ''>(() => {
    const other = clubs.find((c) => c.id !== (defaultHomeClubId ?? clubs[0]?.id));
    return other?.id ?? '';
  });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<SimulationResult | null>(null);

  const homeId: number | '' =
    clubs.length === 0
      ? ''
      : selectedHomeId !== '' && clubs.some((c) => c.id === selectedHomeId)
        ? selectedHomeId
        : (defaultHomeClubId ?? clubs[0].id);

  const awayId: number | '' =
    clubs.length < 2
      ? ''
      : selectedAwayId !== '' && selectedAwayId !== homeId && clubs.some((c) => c.id === selectedAwayId)
        ? selectedAwayId
        : (clubs.find((c) => c.id !== homeId)?.id ?? '');

  const swapClubs = () => {
    if (homeId === '' || awayId === '') return;
    setSelectedHomeId(awayId);
    setSelectedAwayId(homeId);
  };

  const runSimulation = async () => {
    if (homeId === '' || awayId === '' || homeId === awayId) return;
    setBusy(true);
    setError(null);
    try {
      const res = await fmApi.simulateMatch({
        home_club_id: Number(homeId),
        away_club_id: Number(awayId),
        iterations: 1000,
      });
      setResult(res);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Simulation failed.');
    } finally {
      setBusy(false);
    }
  };

  if (clubs.length < 2) {
    return (
      <div className="rounded-xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500 dark:border-slate-700">
        Create at least two clubs to run a Poisson match simulation.
      </div>
    );
  }

  return (
    <section className="space-y-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
      <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 pb-3 dark:border-slate-800">
        <div className="flex items-center gap-2.5">
          <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-600 text-white">
            <Trophy className="h-5 w-5" />
          </span>
          <div>
            <h2 className="text-lg font-semibold leading-tight">Poisson Match Simulator</h2>
            <p className="text-xs text-slate-500">
              1,000 Monte Carlo Poisson runs using Attack vs Defense ratings &amp; Midfield control
            </p>
          </div>
        </div>
      </div>

      {/* Team picker */}
      <div className="grid items-end gap-3 sm:grid-cols-[1fr_auto_1fr_auto]">
        <label className="block text-sm">
          <span className="mb-1 block text-xs font-medium text-slate-500">Home Club</span>
          <select
            aria-label="Home club"
            className="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
            value={homeId}
            onChange={(e) => setSelectedHomeId(Number(e.target.value))}
          >
            {clubs.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name} ({c.short_name}) Â· {c.formation}
              </option>
            ))}
          </select>
        </label>

        <button
          type="button"
          onClick={swapClubs}
          aria-label="Swap home and away clubs"
          className="flex h-9 items-center justify-center rounded-md border border-slate-300 px-2.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
        >
          <ArrowLeftRight className="h-4 w-4" />
        </button>

        <label className="block text-sm">
          <span className="mb-1 block text-xs font-medium text-slate-500">Away Club</span>
          <select
            aria-label="Away club"
            className="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
            value={awayId}
            onChange={(e) => setSelectedAwayId(Number(e.target.value))}
          >
            {clubs.map((c) => (
              <option key={c.id} value={c.id} disabled={c.id === homeId}>
                {c.name} ({c.short_name}) Â· {c.formation}
              </option>
            ))}
          </select>
        </label>

        <button
          type="button"
          disabled={busy || homeId === '' || awayId === '' || homeId === awayId}
          onClick={() => void runSimulation()}
          className="inline-flex h-9 items-center justify-center gap-2 rounded-md bg-emerald-600 px-4 text-sm font-medium text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
        >
          <Play className="h-4 w-4" />
          {busy ? 'Simulatingâ€¦' : 'Simulate Match'}
        </button>
      </div>

      {error && (
        <div className="rounded-md bg-rose-50 px-3 py-2 text-sm text-rose-700 dark:bg-rose-950 dark:text-rose-200">
          {error}
        </div>
      )}

      {result && (
        <div className="space-y-5">
          {/* Scoreboard */}
          <div className="rounded-xl border border-slate-200 bg-gradient-to-br from-slate-900 to-slate-800 p-5 text-white dark:border-slate-700">
            <div className="grid grid-cols-[1fr_auto_1fr] items-center gap-4 text-center">
              <div>
                <div className="inline-flex items-center gap-1.5 text-xs uppercase tracking-wider text-emerald-400">
                  <Shield className="h-3.5 w-3.5" /> Home Â· {result.home_club.formation}
                </div>
                <div className="mt-1 text-lg font-bold sm:text-xl">{result.home_club.name}</div>
                <div className="text-xs text-slate-300">
                  OVR {result.home_club.overall_rating} Â· xG {result.expected_goals.home.toFixed(2)}
                </div>
              </div>

              <div className="px-2">
                <div className="text-4xl font-extrabold tracking-tight sm:text-5xl">
                  {result.simulated_match.home_goals} <span className="text-slate-400">-</span> {result.simulated_match.away_goals}
                </div>
                <div className="mt-1 text-[11px] uppercase tracking-wider text-slate-400">
                  Simulated Full-Time
                </div>
              </div>

              <div>
                <div className="inline-flex items-center gap-1.5 text-xs uppercase tracking-wider text-sky-400">
                  <Shield className="h-3.5 w-3.5" /> Away Â· {result.away_club.formation}
                </div>
                <div className="mt-1 text-lg font-bold sm:text-xl">{result.away_club.name}</div>
                <div className="text-xs text-slate-300">
                  OVR {result.away_club.overall_rating} Â· xG {result.expected_goals.away.toFixed(2)}
                </div>
              </div>
            </div>
          </div>

          {/* Win / Draw / Loss Probability Bar */}
          <div className="space-y-2 rounded-lg border border-slate-100 bg-slate-50/70 p-4 dark:border-slate-800 dark:bg-slate-800/40">
            <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
              <span className="font-semibold">
                Win Probability ({result.probabilities.iterations.toLocaleString()} Poisson simulations)
              </span>
              <span className="text-slate-500">
                Most likely score:{' '}
                <strong>
                  {result.probabilities.most_likely_score.home} - {result.probabilities.most_likely_score.away}
                </strong>{' '}
                ({result.probabilities.most_likely_score.probability}%)
              </span>
            </div>

            <div
              role="img"
              aria-label={`Win probability: ${result.home_club.short_name} ${result.probabilities.home_win}%, Draw ${result.probabilities.draw}%, ${result.away_club.short_name} ${result.probabilities.away_win}%`}
              className="flex h-7 w-full overflow-hidden rounded-full text-xs font-bold text-white shadow-inner"
            >
              <div
                className="flex items-center justify-center bg-emerald-600 transition-all"
                style={{ width: `${result.probabilities.home_win}%` }}
              >
                {result.probabilities.home_win >= 10 ? `${result.probabilities.home_win}%` : ''}
              </div>
              <div
                className="flex items-center justify-center bg-slate-500 transition-all"
                style={{ width: `${result.probabilities.draw}%` }}
              >
                {result.probabilities.draw >= 10 ? `${result.probabilities.draw}%` : ''}
              </div>
              <div
                className="flex items-center justify-center bg-sky-600 transition-all"
                style={{ width: `${result.probabilities.away_win}%` }}
              >
                {result.probabilities.away_win >= 10 ? `${result.probabilities.away_win}%` : ''}
              </div>
            </div>

            <div className="flex flex-wrap justify-between text-xs text-slate-600 dark:text-slate-300">
              <span>
                <span className="mr-1.5 inline-block h-2.5 w-2.5 rounded-full bg-emerald-600" />
                {result.home_club.short_name} Win: <strong>{result.probabilities.home_win}%</strong> ({result.probabilities.home_wins_count})
              </span>
              <span>
                <span className="mr-1.5 inline-block h-2.5 w-2.5 rounded-full bg-slate-500" />
                Draw: <strong>{result.probabilities.draw}%</strong> ({result.probabilities.draws_count})
              </span>
              <span>
                <span className="mr-1.5 inline-block h-2.5 w-2.5 rounded-full bg-sky-600" />
                {result.away_club.short_name} Win: <strong>{result.probabilities.away_win}%</strong> ({result.probabilities.away_wins_count})
              </span>
            </div>
          </div>

          {/* Stats + Key Match Events */}
          <div className="grid gap-5 lg:grid-cols-2">
            {/* Match stats & tactical line ratings */}
            <div className="space-y-3 rounded-lg border border-slate-100 p-4 dark:border-slate-800">
              <h3 className="text-sm font-semibold">Match Stats &amp; Line Matchup</h3>
              <div className="space-y-2 text-xs">
                {[
                  ['Possession', `${result.simulated_match.stats.possession.home}%`, `${result.simulated_match.stats.possession.away}%`],
                  ['Expected Goals (Î»)', result.expected_goals.home.toFixed(2), result.expected_goals.away.toFixed(2)],
                  ['Shots (On Target)', `${result.simulated_match.stats.shots.home} (${result.simulated_match.stats.shots_on_target.home})`, `${result.simulated_match.stats.shots.away} (${result.simulated_match.stats.shots_on_target.away})`],
                ].map(([label, homeVal, awayVal]) => (
                  <div key={label} className="flex items-center justify-between border-b border-slate-100 pb-1.5 dark:border-slate-800">
                    <span className="font-mono font-semibold text-emerald-700 dark:text-emerald-400">{homeVal}</span>
                    <span className="text-slate-500">{label}</span>
                    <span className="font-mono font-semibold text-sky-700 dark:text-sky-400">{awayVal}</span>
                  </div>
                ))}
              </div>

              <div className="pt-1 space-y-1.5">
                {LINE_KEYS.map((key) => {
                  const h = result.home_club.line_ratings[key];
                  const a = result.away_club.line_ratings[key];
                  return (
                    <div key={key} className="flex items-center justify-between text-xs">
                      <span className="w-12 font-mono font-semibold text-emerald-700 dark:text-emerald-400">
                        {h.average.toFixed(1)}
                      </span>
                      <span className="text-slate-500">
                        {h.code} Â· {h.label}
                      </span>
                      <span className="w-12 text-right font-mono font-semibold text-sky-700 dark:text-sky-400">
                        {a.average.toFixed(1)}
                      </span>
                    </div>
                  );
                })}
              </div>
            </div>

            {/* Key Match Highlights */}
            <div className="space-y-3 rounded-lg border border-slate-100 p-4 dark:border-slate-800">
              <h3 className="text-sm font-semibold">Match Highlights</h3>
              <ul className="space-y-2 text-xs">
                {result.simulated_match.events.map((ev, idx) => (
                  <li
                    key={idx}
                    className="flex items-start gap-2.5 rounded-md border border-slate-100 bg-slate-50/70 px-3 py-2 dark:border-slate-800 dark:bg-slate-800/40"
                  >
                    <span className="w-8 shrink-0 font-mono font-bold text-slate-500">{ev.minute}&apos;</span>
                    <div className="min-w-0 flex-1">
                      <div className="mb-0.5 flex items-center gap-1.5">
                        <EventBadge type={ev.type} />
                        <span className="font-semibold">{ev.club_name}</span>
                      </div>
                      <p className="text-slate-600 dark:text-slate-300">{ev.description}</p>
                    </div>
                  </li>
                ))}
              </ul>
            </div>
          </div>
        </div>
      )}
    </section>
  );
}
