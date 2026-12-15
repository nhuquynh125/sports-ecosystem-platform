import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import {
  AlertTriangle,
  Bot,
  RefreshCw,
  Send,
  ShieldAlert,
  Sparkles,
  Swords,
} from 'lucide-react';
import {
  FORMATION_NAMES,
  fmApi,
  slotsToRecord,
  type ClubAnalysis,
  type FormationName,
  type LineKey,
  type Slots,
} from '@/lib/fm';

interface ChatMessage {
  id: number;
  role: 'manager' | 'coach';
  text: string;
  highlights?: string[];
  source?: string;
}

const LINE_KEYS: LineKey[] = ['attack', 'midfield', 'defense', 'goalkeeper'];

const QUICK_QUESTIONS = [
  'Äá»™i hÃ¬nh yáº¿u á»Ÿ Ä‘Ã¢u?',
  'Where is my lineup weak?',
  'How should I counter the opponent?',
  'What lineup changes do you suggest?',
];

function barColor(avg: number): string {
  if (avg >= 80) return 'bg-emerald-500';
  if (avg >= 70) return 'bg-lime-500';
  if (avg >= 65) return 'bg-amber-400';
  return 'bg-rose-500';
}

function ratingBadgeColor(avg: number): string {
  if (avg >= 80) return 'text-emerald-700 bg-emerald-50 dark:bg-emerald-950 dark:text-emerald-300';
  if (avg >= 70) return 'text-lime-700 bg-lime-50 dark:bg-lime-950 dark:text-lime-300';
  if (avg >= 65) return 'text-amber-700 bg-amber-50 dark:bg-amber-950 dark:text-amber-300';
  return 'text-rose-700 bg-rose-50 dark:bg-rose-950 dark:text-rose-300';
}

export function AssistantCoachPanel({
  clubId,
  formation,
  slots,
  canEdit,
  onApplyFormation,
}: {
  clubId: number;
  formation: FormationName;
  slots: Slots;
  canEdit: boolean;
  onApplyFormation: (nextFormation: FormationName) => void;
}) {
  const [opponentFormation, setOpponentFormation] = useState<FormationName>('4-3-3');
  const [analysis, setAnalysis] = useState<ClubAnalysis | null>(null);
  const [analyzing, setAnalyzing] = useState(false);
  const [analyzeError, setAnalyzeError] = useState<string | null>(null);

  const [question, setQuestion] = useState('');
  const [asking, setAsking] = useState(false);
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const requestSeqRef = useRef(0);

  const runAnalysis = useCallback(async () => {
    const seq = ++requestSeqRef.current;
    setAnalyzing(true);
    setAnalyzeError(null);
    try {
      const res = await fmApi.analyzeClub(clubId, {
        opponent_formation: opponentFormation,
        formation,
        slots: slotsToRecord(slots),
      });
      if (seq === requestSeqRef.current) {
        setAnalysis(res);
      }
    } catch (e) {
      if (seq === requestSeqRef.current) {
        setAnalyzeError(e instanceof Error ? e.message : 'Failed to analyze lineup.');
      }
    } finally {
      if (seq === requestSeqRef.current) {
        setAnalyzing(false);
      }
    }
  }, [clubId, opponentFormation, formation, slots]);

  // Reset chat when switching clubs, and auto-analyze on lineup / opponent changes
  useEffect(() => {
    setMessages([]);
  }, [clubId]);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      void runAnalysis();
    }, 150);
    return () => window.clearTimeout(timer);
  }, [runAnalysis]);

  const sendQuestion = async (text: string) => {
    const trimmed = text.trim();
    if (!trimmed || asking) return;

    const userMsg: ChatMessage = { id: Date.now(), role: 'manager', text: trimmed };
    setMessages((prev) => [...prev, userMsg]);
    setQuestion('');
    setAsking(true);

    try {
      const res = await fmApi.askCoach(clubId, {
        question: trimmed,
        opponent_formation: opponentFormation,
        formation,
        slots: slotsToRecord(slots),
      });
      setMessages((prev) => [
        ...prev,
        {
          id: Date.now() + 1,
          role: 'coach',
          text: res.answer,
          highlights: res.highlights,
          source: res.source,
        },
      ]);
    } catch (e) {
      setMessages((prev) => [
        ...prev,
        {
          id: Date.now() + 1,
          role: 'coach',
          text: e instanceof Error ? e.message : 'Assistant Coach could not answer right now.',
        },
      ]);
    } finally {
      setAsking(false);
    }
  };

  const handleSubmit = (e: FormEvent) => {
    e.preventDefault();
    void sendQuestion(question);
  };

  const reqMissing = analysis?.bench_gaps.required_missing_positions ?? [];
  const otherMissing = (analysis?.bench_gaps.missing_positions ?? []).filter(
    (p) => !reqMissing.includes(p),
  );

  return (
    <section className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-900">
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 pb-3 dark:border-slate-800">
        <div className="flex items-center gap-2.5">
          <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-600 text-white">
            <Bot className="h-5 w-5" />
          </span>
          <div>
            <h2 className="text-lg font-semibold leading-tight">Assistant Coach AI</h2>
            <p className="text-xs text-slate-500">
              Live tactical diagnostics, counter-formation advice &amp; Q&amp;A
            </p>
          </div>
        </div>
        <div className="flex items-center gap-2">
          {analysis && (
            <span className="rounded-md bg-slate-100 px-2.5 py-1 text-xs font-semibold dark:bg-slate-800">
              XI OVR: <span className="text-emerald-600">{analysis.overall_rating}</span>
            </span>
          )}
          <button
            type="button"
            onClick={() => void runAnalysis()}
            disabled={analyzing}
            className="inline-flex items-center gap-1.5 rounded-md border border-slate-300 px-2.5 py-1 text-xs font-medium hover:bg-slate-100 disabled:opacity-50 dark:border-slate-700 dark:hover:bg-slate-800"
          >
            <RefreshCw className={`h-3.5 w-3.5 ${analyzing ? 'animate-spin' : ''}`} />
            {analyzing ? 'Analyzingâ€¦' : 'Re-analyze'}
          </button>
        </div>
      </div>

      {analyzeError && (
        <div className="mb-4 rounded-md bg-rose-50 px-3 py-2 text-sm text-rose-700 dark:bg-rose-950 dark:text-rose-200">
          {analyzeError}
        </div>
      )}

      {analysis && (
        <div className="grid gap-5 lg:grid-cols-3">
          {/* Column 1: Line strength bars & summary */}
          <div className="space-y-3 rounded-lg border border-slate-100 bg-slate-50/70 p-3.5 dark:border-slate-800 dark:bg-slate-800/40">
            <div className="flex items-center justify-between">
              <h3 className="text-sm font-semibold">Line Strength (ATK / MID / DEF / GK)</h3>
              <span className="text-xs text-slate-500">{analysis.formation}</span>
            </div>

            <div className="space-y-2.5">
              {LINE_KEYS.map((key) => {
                const line = analysis.line_ratings[key];
                const pct = Math.max(0, Math.min(100, line.average));
                return (
                  <div key={key} className="space-y-1">
                    <div className="flex items-center justify-between text-xs">
                      <span className="font-medium">
                        <span className="mr-1.5 inline-block w-8 font-mono font-bold text-slate-500">
                          {line.code}
                        </span>
                        {line.label}
                        <span className="ml-1.5 text-slate-400">
                          ({line.players_count}/{line.expected_slots})
                        </span>
                      </span>
                      <span className={`rounded px-1.5 py-0.5 font-mono font-bold ${ratingBadgeColor(line.average)}`}>
                        {line.average.toFixed(1)}
                      </span>
                    </div>
                    <div className="h-2.5 w-full overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700">
                      <div
                        className={`h-full rounded-full transition-all duration-300 ${barColor(line.average)}`}
                        style={{ width: `${pct}%` }}
                      />
                    </div>
                  </div>
                );
              })}
            </div>

            <p className="pt-1 text-xs leading-relaxed text-slate-600 dark:text-slate-300">
              {analysis.summary}
            </p>
          </div>

          {/* Column 2: Weak-spot & bench warnings + Counter-formation */}
          <div className="space-y-4">
            {/* Weak spots & bench depth */}
            <div className="space-y-2.5 rounded-lg border border-slate-100 bg-slate-50/70 p-3.5 dark:border-slate-800 dark:bg-slate-800/40">
              <h3 className="flex items-center gap-1.5 text-sm font-semibold">
                <AlertTriangle className="h-4 w-4 text-amber-500" />
                Weak Spots &amp; Bench Warnings
              </h3>

              {analysis.weak_positions.length === 0 ? (
                <p className="rounded bg-emerald-50 px-2.5 py-1.5 text-xs text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">
                  All 11 starters are in natural positions and rated &ge; 65 OVR.
                </p>
              ) : (
                <ul className="max-h-36 space-y-1.5 overflow-y-auto pr-1 text-xs">
                  {analysis.weak_positions.map((w) => (
                    <li
                      key={`${w.slot_index}-${w.slot_role}`}
                      className={`rounded-md border px-2.5 py-1.5 ${
                        w.severity === 'critical'
                          ? 'border-rose-200 bg-rose-50/80 text-rose-800 dark:border-rose-900 dark:bg-rose-950/50 dark:text-rose-200'
                          : 'border-amber-200 bg-amber-50/80 text-amber-900 dark:border-amber-900 dark:bg-amber-950/50 dark:text-amber-200'
                      }`}
                    >
                      <div className="flex items-center justify-between font-semibold">
                        <span>
                          {w.slot_role} Â· {w.player ? `${w.player.name} (${w.player.overall_rating} OVR)` : 'Empty slot'}
                        </span>
                        <span className="uppercase tracking-wide text-[10px]">{w.severity}</span>
                      </div>
                      <p className="mt-0.5 text-[11px] opacity-90">{w.reasons.join(' Â· ')}</p>
                    </li>
                  ))}
                </ul>
              )}

              <div className="border-t border-slate-200 pt-2 dark:border-slate-700">
                <div className="flex items-center gap-1.5 text-xs font-semibold text-slate-700 dark:text-slate-200">
                  <ShieldAlert className="h-3.5 w-3.5 text-amber-500" />
                  Bench Depth ({analysis.bench_gaps.bench_total} subs)
                </div>
                {reqMissing.length === 0 && otherMissing.length === 0 ? (
                  <p className="mt-1 text-xs text-emerald-700 dark:text-emerald-300">
                    Every position has substitute cover on the bench.
                  </p>
                ) : (
                  <div className="mt-1.5 space-y-1 text-xs">
                    {reqMissing.length > 0 && (
                      <p className="text-rose-700 dark:text-rose-300">
                        <strong>0 subs in active formation:</strong> {reqMissing.join(', ')}
                      </p>
                    )}
                    {otherMissing.length > 0 && (
                      <p className="text-slate-500">
                        Other positions with 0 subs: {otherMissing.join(', ')}
                      </p>
                    )}
                  </div>
                )}
              </div>
            </div>

            {/* Counter-formation recommender */}
            <div className="space-y-2.5 rounded-lg border border-slate-100 bg-slate-50/70 p-3.5 dark:border-slate-800 dark:bg-slate-800/40">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="flex items-center gap-1.5 text-sm font-semibold">
                  <Swords className="h-4 w-4 text-emerald-600" />
                  Counter-Formation
                </h3>
                <label className="flex items-center gap-1.5 text-xs">
                  <span className="text-slate-500">Opponent:</span>
                  <select
                    aria-label="Opponent formation"
                    className="rounded border border-slate-300 bg-white px-2 py-1 text-xs font-medium dark:border-slate-700 dark:bg-slate-800"
                    value={opponentFormation}
                    onChange={(e) => setOpponentFormation(e.target.value as FormationName)}
                  >
                    {FORMATION_NAMES.map((f) => (
                      <option key={f} value={f}>
                        {f}
                      </option>
                    ))}
                  </select>
                </label>
              </div>

              <div className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-emerald-50 px-3 py-2 dark:bg-emerald-950/60">
                <div>
                  <span className="text-[11px] uppercase tracking-wide text-emerald-700 dark:text-emerald-300">
                    Recommended vs {analysis.counter_formation.opponent_formation}
                  </span>
                  <div className="flex items-baseline gap-2">
                    <span className="text-lg font-bold text-emerald-700 dark:text-emerald-300">
                      {analysis.counter_formation.recommended_formation}
                    </span>
                    <span className="text-xs text-slate-600 dark:text-slate-300">
                      Fit {analysis.counter_formation.squad_fit_score}/100 Â· Alt: {analysis.counter_formation.alternative_formation}
                    </span>
                  </div>
                </div>
                {canEdit && formation !== analysis.counter_formation.recommended_formation && (
                  <button
                    type="button"
                    onClick={() => onApplyFormation(analysis.counter_formation.recommended_formation)}
                    className="rounded bg-emerald-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-emerald-700"
                  >
                    Apply {analysis.counter_formation.recommended_formation}
                  </button>
                )}
              </div>

              <p className="text-xs leading-relaxed text-slate-600 dark:text-slate-300">
                {analysis.counter_formation.explanation}
              </p>
              <ul className="list-disc space-y-0.5 pl-4 text-[11px] text-slate-500 dark:text-slate-400">
                {analysis.counter_formation.key_tactics.map((tip, idx) => (
                  <li key={idx}>{tip}</li>
                ))}
              </ul>
            </div>
          </div>

          {/* Column 3: Interactive Ask Assistant Coach chat */}
          <div className="flex flex-col rounded-lg border border-slate-100 bg-slate-50/70 p-3.5 dark:border-slate-800 dark:bg-slate-800/40">
            <div className="mb-2 flex items-center justify-between">
              <h3 className="flex items-center gap-1.5 text-sm font-semibold">
                <Sparkles className="h-4 w-4 text-emerald-600" />
                Ask Assistant Coach
              </h3>
              <span className="text-[11px] text-slate-400">EN / VI</span>
            </div>

            <div className="mb-2.5 flex flex-wrap gap-1.5">
              {QUICK_QUESTIONS.map((q) => (
                <button
                  key={q}
                  type="button"
                  disabled={asking}
                  onClick={() => void sendQuestion(q)}
                  className="rounded-full border border-slate-200 bg-white px-2.5 py-1 text-[11px] text-slate-700 hover:border-emerald-400 hover:text-emerald-700 disabled:opacity-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                >
                  {q}
                </button>
              ))}
            </div>

            <div className="mb-3 flex-1 space-y-2.5 overflow-y-auto rounded-md border border-slate-200 bg-white p-2.5 dark:border-slate-700 dark:bg-slate-900 min-h-[210px] max-h-[300px]">
              {messages.length === 0 && (
                <p className="py-10 text-center text-xs text-slate-400">
                  Ask anything about weak spots, bench depth, best XI swaps, or countering {opponentFormation}.
                </p>
              )}
              {messages.map((m) => (
                <div
                  key={m.id}
                  className={`flex flex-col ${m.role === 'manager' ? 'items-end' : 'items-start'}`}
                >
                  <div
                    className={`max-w-[92%] rounded-lg px-3 py-2 text-xs leading-relaxed ${
                      m.role === 'manager'
                        ? 'bg-emerald-600 text-white'
                        : 'bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-100'
                    }`}
                  >
                    <p>{m.text}</p>
                    {m.highlights && m.highlights.length > 0 && (
                      <div className="mt-1.5 flex flex-wrap gap-1">
                        {m.highlights.map((h, i) => (
                          <span
                            key={i}
                            className="rounded bg-white/80 px-1.5 py-0.5 text-[10px] font-medium text-slate-700 dark:bg-slate-700 dark:text-slate-200"
                          >
                            {h}
                          </span>
                        ))}
                      </div>
                    )}
                  </div>
                </div>
              ))}
              {asking && (
                <div className="text-xs italic text-slate-400">Assistant Coach is reviewing squad metricsâ€¦</div>
              )}
            </div>

            <form onSubmit={handleSubmit} className="flex gap-2">
              <input
                type="text"
                value={question}
                onChange={(e) => setQuestion(e.target.value)}
                placeholder="Ask e.g. Äá»™i hÃ¬nh yáº¿u á»Ÿ Ä‘Ã¢u?"
                className="flex-1 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800"
              />
              <button
                type="submit"
                disabled={asking || question.trim().length < 2}
                aria-label="Send question"
                className="inline-flex items-center gap-1 rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-50"
              >
                <Send className="h-3.5 w-3.5" />
                Ask
              </button>
            </form>
          </div>
        </div>
      )}
    </section>
  );
}
