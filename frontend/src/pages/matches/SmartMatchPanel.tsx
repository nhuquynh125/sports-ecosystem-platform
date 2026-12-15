import { BarChart3, Check, RefreshCw, Send, Sparkles } from 'lucide-react'
import { useState } from 'react'
import { getErrorMessage } from '@/api/client'
import {
  useInvitePlayer,
  useSmartMatch,
  useSmartMatchEvaluation,
  type FeatureBreakdown,
  type PickupMatch,
} from '@/api/sporthub'
import { EmptyState } from '@/components/shared/EmptyState'
import { Modal } from '@/components/shared/Modal'
import { UserAvatar } from '@/components/shared/UserAvatar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { toast } from '@/lib/toast'

const FEATURES: { key: keyof FeatureBreakdown; label: string }[] = [
  { key: 'sport_match', label: 'Sport match' },
  { key: 'skill_level_proximity', label: 'Skill level' },
  { key: 'area_match', label: 'Area' },
  { key: 'availability_overlap_ratio', label: 'Availability' },
  { key: 'on_time_attendance_rate', label: 'Attendance' },
  { key: 'avg_rating', label: 'Peer rating' },
  { key: 'co_play_history', label: 'Co-play history' },
]

function pctVariant(pct: number) {
  return pct >= 75 ? 'success' : pct >= 50 ? 'warning' : 'secondary'
}

function fmtMetric(v: number) {
  return `${(v * 100).toFixed(1)}%`
}

export function SmartMatchPanel({ match, canInvite }: { match: PickupMatch; canInvite: boolean }) {
  const query = useSmartMatch(match.id)
  const evalQuery = useSmartMatchEvaluation(3)
  const invite = useInvitePlayer()
  const [invited, setInvited] = useState<Set<number>>(new Set())
  const [pending, setPending] = useState<number | null>(null)
  const [evalOpen, setEvalOpen] = useState(false)

  function onInvite(userId: number, name: string) {
    setPending(userId)
    invite.mutate(
      { match, userId },
      {
        onSuccess: () => {
          setInvited((prev) => new Set(prev).add(userId))
          toast.success('Invitation sent', `${name} got a message with the match link.`)
        },
        onSettled: () => setPending(null),
      },
    )
  }

  const evalData = evalQuery.data
  const p3Row = evalData?.metrics_table.find((r) => r.metric === 'Precision@3')

  return (
    <>
      <Card>
        <CardHeader className="flex-row items-start justify-between space-y-0">
          <div className="space-y-1.5">
            <CardTitle className="flex items-center gap-2">
              <Sparkles className="size-5 text-highlight" aria-hidden />
              AI Smart Match
              <Badge variant="secondary">v2</Badge>
            </CardTitle>
            <CardDescription>7-factor ranking with Co-Play History. Advisory only.</CardDescription>
          </div>
          <div className="flex items-center gap-1">
            <Button
              variant="outline"
              size="sm"
              onClick={() => setEvalOpen(true)}
              aria-label="Open AI evaluation metrics"
            >
              <BarChart3 className="size-4" aria-hidden />
              Benchmark
            </Button>
            <Button
              variant="ghost"
              size="icon"
              onClick={() => void query.refetch()}
              disabled={query.isFetching}
              aria-label="Refresh recommendations"
            >
              <RefreshCw className={query.isFetching ? 'animate-spin' : undefined} aria-hidden />
            </Button>
          </div>
        </CardHeader>

        <CardContent className="space-y-4">
          {/* AI Evaluation v2 Precision@3 Summary Strip */}
          {evalData && p3Row && (
            <button
              type="button"
              onClick={() => setEvalOpen(true)}
              className="flex w-full items-center justify-between gap-2 rounded-lg border bg-accent/35 px-3 py-2 text-left text-xs transition-colors hover:bg-accent/55"
            >
              <div className="min-w-0">
                <p className="font-semibold text-foreground">Smart Match v2 Evaluation</p>
                <p className="text-muted-foreground">
                  Precision@3: <span className="font-medium text-foreground tabular-nums">{fmtMetric(p3Row.v2)}</span>{' '}
                  vs v1 {fmtMetric(p3Row.v1)}
                </p>
              </div>
              <Badge variant="success" className="shrink-0 tabular-nums">
                +{p3Row.improvement_pct}%
              </Badge>
            </button>
          )}

          {query.isPending ? (
            <div className="space-y-3">
              {[0, 1, 2].map((i) => (
                <Skeleton key={i} className="h-14" />
              ))}
            </div>
          ) : query.isError ? (
            <EmptyState icon={Sparkles} title="No recommendations" description={getErrorMessage(query.error)} />
          ) : query.data.length === 0 ? (
            <EmptyState icon={Sparkles} title="No candidates yet" description="Nobody with a matching sport profile is free to invite." />
          ) : (
            <ul className="divide-y">
              {query.data.map((rec) => {
                const pct = Math.round(rec.suitability_pct)
                const done = invited.has(rec.user.id)
                return (
                  <li key={rec.user.id} className="flex items-center gap-3 py-3">
                    <UserAvatar name={rec.user.full_name} src={rec.user.avatar_url} />
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-1.5">
                        <p className="truncate text-sm font-medium">{rec.user.full_name}</p>
                        {rec.co_play_count > 0 && (
                          <Badge variant="outline" className="text-[10px] px-1.5 py-0">
                            {rec.co_play_count}x played
                          </Badge>
                        )}
                      </div>
                      <div className="group relative inline-block">
                        <button
                          type="button"
                          className="rounded text-xs text-muted-foreground underline decoration-dotted underline-offset-2"
                          aria-label={`Why ${rec.user.full_name} matches`}
                        >
                          Why this match?
                        </button>
                        <div
                          role="tooltip"
                          className="invisible absolute left-0 top-full z-20 mt-1 w-60 rounded-lg border bg-popover p-3 text-xs opacity-0 shadow-xl transition-opacity group-focus-within:visible group-focus-within:opacity-100 group-hover:visible group-hover:opacity-100"
                        >
                          {FEATURES.map(({ key, label }) => (
                            <div key={key} className="mb-1.5 last:mb-0">
                              <div className="flex justify-between">
                                <span>{label}</span>
                                <span className="tabular-nums">{Math.round(rec.breakdown[key] * 100)}%</span>
                              </div>
                              <div className="mt-0.5 h-1 overflow-hidden rounded-full bg-muted">
                                <div className="h-full bg-primary" style={{ width: `${Math.round(rec.breakdown[key] * 100)}%` }} />
                              </div>
                            </div>
                          ))}
                        </div>
                      </div>
                    </div>
                    <Badge variant={pctVariant(pct)} className="tabular-nums">
                      {pct}%
                    </Badge>
                    {canInvite && (
                      <Button
                        size="sm"
                        variant={done ? 'secondary' : 'outline'}
                        disabled={done || (invite.isPending && pending === rec.user.id)}
                        loading={invite.isPending && pending === rec.user.id}
                        onClick={() => onInvite(rec.user.id, rec.user.full_name)}
                      >
                        {done ? <Check aria-hidden /> : <Send aria-hidden />}
                        {done ? 'Invited' : 'Invite'}
                      </Button>
                    )}
                  </li>
                )
              })}
            </ul>
          )}
        </CardContent>
      </Card>

      <Modal
        open={evalOpen}
        onOpenChange={setEvalOpen}
        title="Smart Match v2 — AI Evaluation Benchmark"
        description="Offline ranking evaluation comparing v1 (6 factors) vs v2 (7 factors with Co-Play History)."
        size="lg"
      >
        {evalQuery.isPending ? (
          <div className="space-y-3">
            <Skeleton className="h-20" />
            <Skeleton className="h-36" />
          </div>
        ) : evalQuery.isError || !evalData ? (
          <EmptyState
            icon={BarChart3}
            title="Evaluation unavailable"
            description={evalQuery.isError ? getErrorMessage(evalQuery.error) : 'Could not load benchmark metrics.'}
          />
        ) : (
          <div className="space-y-5">
            <div className="grid gap-3 sm:grid-cols-3">
              {evalData.metrics_table.map((row) => (
                <div key={row.metric} className="rounded-lg border bg-muted/25 p-3">
                  <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{row.metric}</p>
                  <p className="mt-1 text-2xl font-semibold tabular-nums">{fmtMetric(row.v2)}</p>
                  <p className="mt-0.5 text-xs text-muted-foreground tabular-nums">
                    v1: {fmtMetric(row.v1)} ·{' '}
                    <span className="font-semibold text-primary">
                      {row.delta >= 0 ? '+' : ''}
                      {(row.delta * 100).toFixed(1)} pts
                    </span>
                  </p>
                </div>
              ))}
            </div>

            <div className="overflow-x-auto rounded-lg border">
              <table className="w-full text-left text-sm">
                <thead className="border-b bg-muted/40 text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="px-4 py-2.5">Metric</th>
                    <th className="px-4 py-2.5 text-right">v1 (6 factors)</th>
                    <th className="px-4 py-2.5 text-right">v2 (7 factors)</th>
                    <th className="px-4 py-2.5 text-right">Delta</th>
                    <th className="px-4 py-2.5 text-right">Gain</th>
                  </tr>
                </thead>
                <tbody className="divide-y tabular-nums">
                  {evalData.metrics_table.map((row) => (
                    <tr key={row.metric}>
                      <td className="px-4 py-2.5 font-medium">{row.metric}</td>
                      <td className="px-4 py-2.5 text-right text-muted-foreground">{fmtMetric(row.v1)}</td>
                      <td className="px-4 py-2.5 text-right font-semibold">{fmtMetric(row.v2)}</td>
                      <td className="px-4 py-2.5 text-right text-primary">
                        {row.delta >= 0 ? '+' : ''}
                        {(row.delta * 100).toFixed(2)}%
                      </td>
                      <td className="px-4 py-2.5 text-right">
                        <Badge variant={row.improvement_pct >= 0 ? 'success' : 'secondary'}>
                          {row.improvement_pct >= 0 ? `+${row.improvement_pct}%` : `${row.improvement_pct}%`}
                        </Badge>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="rounded-lg border bg-muted/20 p-3 text-xs text-muted-foreground">
              <p className="font-medium text-foreground">
                Benchmark dataset: {evalData.dataset.scenarios_count} scenarios × {evalData.dataset.candidates_per_scenario} candidates ({evalData.dataset.total_evaluations} evaluations)
              </p>
              <p className="mt-1">
                v2 adds <span className="font-medium text-foreground">co_play_history (15%)</span> combining shared match frequency and past host-candidate peer ratings.
              </p>
            </div>
          </div>
        )}
      </Modal>
    </>
  )
}
