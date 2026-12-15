import {
  CalendarDays,
  CheckCircle2,
  Circle,
  Clock,
  Flame,
  Route,
  Sparkles,
  Target,
} from 'lucide-react'
import { useMemo, useState } from 'react'
import { getErrorMessage } from '@/api/client'
import {
  formatMinutes,
  formatPace,
  GOAL_METRIC_META,
  localDate,
  useGenerateTrainingPlan,
  useTogglePlanDetail,
  useTrainingPlans,
  type SessionType,
  type TrainingPlan,
  type TrainingPlanDetail,
} from '@/api/sportiq'
import { useSports } from '@/api/sports'
import { EmptyState } from '@/components/EmptyState'
import { Field } from '@/components/Field'
import { PageHeader } from '@/components/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { toast } from '@/lib/toast'
import { cn, formatDate } from '@/lib/utils'
import { SportIQTabs } from '@/components/SportIQTabs'

const DAY_NAMES = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as const

const SESSION_META: Record<SessionType, { label: string; badge: 'default' | 'success' | 'warning' | 'highlight' | 'secondary' }> = {
  easy: { label: 'Easy', badge: 'success' },
  interval: { label: 'Interval', badge: 'highlight' },
  long: { label: 'Long Run', badge: 'default' },
  rest: { label: 'Rest', badge: 'secondary' },
}

const PRESET_GOALS = [
  '5km 35 phÃºt â†’ 28 phÃºt',
  '10km 65 phÃºt â†’ 55 phÃºt',
  '3km 22 phÃºt â†’ 18 phÃºt',
]

interface WeekGroup {
  weekNumber: number
  days: TrainingPlanDetail[]
  totalKm: number
  totalMin: number
  volumeChangePct: number | null
}

function groupByWeek(details: TrainingPlanDetail[]): WeekGroup[] {
  const map = new Map<number, TrainingPlanDetail[]>()
  for (const d of details) {
    const list = map.get(d.week_number) ?? []
    list.push(d)
    map.set(d.week_number, list)
  }

  const weeks = [...map.entries()]
    .sort((a, b) => a[0] - b[0])
    .map(([weekNumber, days]) => {
      const sorted = [...days].sort((a, b) => a.day_of_week - b.day_of_week)
      const totalKm = Math.round(sorted.reduce((sum, d) => sum + (d.target_distance_km ?? 0), 0) * 10) / 10
      const totalMin = sorted.reduce((sum, d) => sum + d.target_duration_min, 0)
      return { weekNumber, days: sorted, totalKm, totalMin, volumeChangePct: null as number | null }
    })

  for (let i = 1; i < weeks.length; i++) {
    const prev = weeks[i - 1].totalKm
    weeks[i].volumeChangePct = prev > 0 ? Math.round(((weeks[i].totalKm - prev) / prev) * 1000) / 10 : 0
  }

  return weeks
}

function GoalProgressCard({ plan }: { plan: TrainingPlan }) {
  const goal = plan.goal
  const planPct = Math.min(100, Math.max(0, Math.round(plan.progress_pct)))
  const goalPct = goal ? Math.min(100, Math.max(0, Math.round(goal.progress_pct))) : null
  const metricMeta = goal ? GOAL_METRIC_META[goal.target_metric] : null

  return (
    <Card>
      <CardHeader className="pb-3">
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div>
            <CardTitle className="flex items-center gap-2 text-lg">
              <Target className="size-5 text-primary" aria-hidden />
              {plan.goal_description}
            </CardTitle>
            <CardDescription className="mt-1 flex flex-wrap items-center gap-3">
              <span className="inline-flex items-center gap-1">
                <CalendarDays className="size-3.5" aria-hidden />
                {formatDate(`${plan.start_date}T00:00:00`)} â€“ {formatDate(`${plan.end_date}T00:00:00`)}
              </span>
              <span>{plan.total_weeks} weeks</span>
              {plan.sport && <span>{plan.sport.name}</span>}
            </CardDescription>
          </div>
          <Badge variant={plan.status === 'completed' ? 'success' : 'secondary'} className="capitalize">
            {plan.status}
          </Badge>
        </div>
      </CardHeader>
      <CardContent className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5 rounded-lg border bg-muted/30 p-3">
          <div className="flex items-center justify-between text-xs font-medium">
            <span>Plan workout completion</span>
            <span className="tabular-nums">
              {plan.completed_sessions} / {plan.total_sessions} workouts ({planPct}%)
            </span>
          </div>
          <div
            className="h-2 overflow-hidden rounded-full bg-muted"
            role="progressbar"
            aria-label="Plan workout completion"
            aria-valuemin={0}
            aria-valuemax={100}
            aria-valuenow={planPct}
          >
            <div className="h-full rounded-full bg-primary transition-all" style={{ width: `${planPct}%` }} />
          </div>
        </div>

        {goal && metricMeta ? (
          <div className="space-y-1.5 rounded-lg border bg-muted/30 p-3">
            <div className="flex items-center justify-between text-xs font-medium">
              <span className="truncate">Linked Goal: {metricMeta.label}</span>
              <span className="shrink-0 tabular-nums">
                {goal.current_value > 0 ? goal.current_value : 'â€”'} / {goal.target_value} {metricMeta.unit} ({goalPct}%)
              </span>
            </div>
            <div
              className="h-2 overflow-hidden rounded-full bg-muted"
              role="progressbar"
              aria-label="Linked goal progress"
              aria-valuemin={0}
              aria-valuemax={100}
              aria-valuenow={goalPct ?? 0}
            >
              <div
                className={cn('h-full rounded-full transition-all', goal.status === 'completed' ? 'bg-success' : 'bg-highlight')}
                style={{ width: `${goalPct ?? 0}%` }}
              />
            </div>
          </div>
        ) : (
          <div className="flex items-center rounded-lg border border-dashed p-3 text-xs text-muted-foreground">
            Check off completed workouts below to log them into SportIQ automatically.
          </div>
        )}
      </CardContent>
    </Card>
  )
}

function DayCell({
  detail,
  isPending,
  onToggle,
}: {
  detail: TrainingPlanDetail
  isPending: boolean
  onToggle: (id: number) => void
}) {
  const meta = SESSION_META[detail.session_type]
  const isRest = detail.session_type === 'rest'

  return (
    <div
      className={cn(
        'flex flex-col justify-between gap-2 rounded-lg border p-3 transition-colors',
        detail.is_completed ? 'border-primary/40 bg-accent/40' : isRest ? 'bg-muted/30' : 'bg-card',
      )}
    >
      <div className="space-y-2">
        <div className="flex items-center justify-between gap-1">
          <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
            {DAY_NAMES[detail.day_of_week] ?? `Day ${detail.day_of_week}`}
          </span>
          <Badge variant={meta.badge}>{meta.label}</Badge>
        </div>

        {!isRest ? (
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs font-medium tabular-nums">
            {detail.target_distance_km != null && detail.target_distance_km > 0 && (
              <span className="inline-flex items-center gap-1">
                <Route className="size-3.5 text-primary" aria-hidden />
                {detail.target_distance_km} km
              </span>
            )}
            <span className="inline-flex items-center gap-1">
              <Clock className="size-3.5 text-muted-foreground" aria-hidden />
              {detail.target_duration_min} min
            </span>
            {detail.target_pace != null && (
              <span className="inline-flex items-center gap-1 text-muted-foreground">
                <Flame className="size-3.5 text-highlight" aria-hidden />
                {formatPace(detail.target_pace)} /km
              </span>
            )}
          </div>
        ) : (
          <p className="text-xs font-medium text-muted-foreground">Recovery &amp; Rest</p>
        )}

        {detail.instructions && <p className="text-xs leading-relaxed text-muted-foreground">{detail.instructions}</p>}
      </div>

      <button
        type="button"
        role="checkbox"
        aria-checked={detail.is_completed}
        disabled={isPending}
        onClick={() => onToggle(detail.id)}
        className={cn(
          'mt-1 inline-flex w-full items-center justify-center gap-1.5 rounded-md border px-2.5 py-1.5 text-xs font-medium transition-colors',
          detail.is_completed
            ? 'border-primary/40 bg-primary/10 text-primary hover:bg-primary/15'
            : 'border-border bg-background text-muted-foreground hover:bg-muted hover:text-foreground',
          isPending && 'opacity-60',
        )}
      >
        {detail.is_completed ? <CheckCircle2 className="size-3.5" aria-hidden /> : <Circle className="size-3.5" aria-hidden />}
        {detail.is_completed ? 'Completed' : 'Mark complete'}
      </button>
    </div>
  )
}

export function TrainingPlansPage() {
  const sports = useSports()
  const plansQuery = useTrainingPlans()
  const generate = useGenerateTrainingPlan()
  const toggle = useTogglePlanDetail()

  const [goalInput, setGoalInput] = useState('5km 35 phÃºt â†’ 28 phÃºt')
  const [sportId, setSportId] = useState('')
  const [totalWeeks, setTotalWeeks] = useState('')
  const [startDate, setStartDate] = useState(localDate())
  const [showStructured, setShowStructured] = useState(false)
  const [curDist, setCurDist] = useState('')
  const [curTime, setCurTime] = useState('')
  const [tgtDist, setTgtDist] = useState('')
  const [tgtTime, setTgtTime] = useState('')
  const [selectedPlanId, setSelectedPlanId] = useState<number | null>(null)
  const [togglingId, setTogglingId] = useState<number | null>(null)

  const plans = useMemo(() => plansQuery.data?.items ?? [], [plansQuery.data?.items])
  const activePlan = useMemo(
    () => plans.find((p) => p.id === selectedPlanId) ?? plans[0] ?? null,
    [plans, selectedPlanId],
  )
  const weeks = useMemo(() => groupByWeek(activePlan?.details ?? []), [activePlan])

  function handleGenerate(e: React.FormEvent) {
    e.preventDefault()
    if (!goalInput.trim() && !tgtDist) {
      toast.error('Enter a goal description', 'For example: 5km 35 phÃºt â†’ 28 phÃºt')
      return
    }
    generate.mutate(
      {
        goal_description: goalInput.trim() || undefined,
        sport_id: sportId ? Number(sportId) : undefined,
        total_weeks: totalWeeks ? Number(totalWeeks) : undefined,
        start_date: startDate || undefined,
        current_distance_km: curDist ? Number(curDist) : undefined,
        current_time_min: curTime ? Number(curTime) : undefined,
        target_distance_km: tgtDist ? Number(tgtDist) : undefined,
        target_time_min: tgtTime ? Number(tgtTime) : undefined,
      },
      {
        onSuccess: (created) => {
          setSelectedPlanId(created.id)
          toast.success('Training plan generated', `${created.total_weeks}-week progressive schedule is ready.`)
        },
        onError: (err) => toast.error('Could not generate plan', getErrorMessage(err)),
      },
    )
  }

  function handleToggle(detailId: number) {
    setTogglingId(detailId)
    toggle.mutate(detailId, {
      onSuccess: (res) => {
        if (res.detail.is_completed) {
          toast.success('Workout completed', 'Synced to SportIQ workouts & goal progress.')
        } else {
          toast.info('Workout marked incomplete')
        }
      },
      onError: (err) => toast.error('Could not update workout', getErrorMessage(err)),
      onSettled: () => setTogglingId(null),
    })
  }

  return (
    <>
      <PageHeader
        title="SportIQ"
        description="AI-generated progressive training plans backed by sports-science rules."
      />
      <SportIQTabs />

      <div className="space-y-6">
        {/* Goal Generator */}
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              <Sparkles className="size-5 text-highlight" aria-hidden />
              AI Training Plan Generator
            </CardTitle>
            <CardDescription>
              Describe your target (e.g. &ldquo;5km 35 phÃºt â†’ 28 phÃºt&rdquo;) or set structured parameters. Weekly volume jumps are strictly capped at &le; 10%.
            </CardDescription>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleGenerate} className="space-y-4">
              <div className="grid gap-4 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_140px_160px]">
                <Field label="Goal description" htmlFor="tp-goal" required>
                  <Input
                    id="tp-goal"
                    value={goalInput}
                    onChange={(e) => setGoalInput(e.target.value)}
                    placeholder="5km 35 phÃºt â†’ 28 phÃºt"
                  />
                </Field>
                <Field label="Sport" htmlFor="tp-sport">
                  <Select id="tp-sport" value={sportId} onChange={(e) => setSportId(e.target.value)}>
                    <option value="">Auto (Running)</option>
                    {(sports.data ?? []).map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.name}
                      </option>
                    ))}
                  </Select>
                </Field>
                <Field label="Weeks" htmlFor="tp-weeks">
                  <Input
                    id="tp-weeks"
                    type="number"
                    min={2}
                    max={24}
                    placeholder="Auto"
                    value={totalWeeks}
                    onChange={(e) => setTotalWeeks(e.target.value)}
                  />
                </Field>
                <Field label="Start date" htmlFor="tp-start">
                  <Input id="tp-start" type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} />
                </Field>
              </div>

              <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs text-muted-foreground">Presets:</span>
                {PRESET_GOALS.map((preset) => (
                  <button
                    key={preset}
                    type="button"
                    onClick={() => setGoalInput(preset)}
                    className="rounded-full border bg-muted/50 px-2.5 py-0.5 text-xs text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground"
                  >
                    {preset}
                  </button>
                ))}
                <button
                  type="button"
                  onClick={() => setShowStructured((v) => !v)}
                  className="ml-auto text-xs font-medium text-primary underline-offset-2 hover:underline"
                >
                  {showStructured ? 'Hide structured fields' : 'Structured overrides (optional)'}
                </button>
              </div>

              {showStructured && (
                <div className="grid gap-4 rounded-lg border bg-muted/20 p-3 sm:grid-cols-4">
                  <Field label="Current dist (km)" htmlFor="tp-cdist">
                    <Input id="tp-cdist" type="number" step="0.1" placeholder="5" value={curDist} onChange={(e) => setCurDist(e.target.value)} />
                  </Field>
                  <Field label="Current time (min)" htmlFor="tp-ctime">
                    <Input id="tp-ctime" type="number" step="0.5" placeholder="35" value={curTime} onChange={(e) => setCurTime(e.target.value)} />
                  </Field>
                  <Field label="Target dist (km)" htmlFor="tp-tdist">
                    <Input id="tp-tdist" type="number" step="0.1" placeholder="5" value={tgtDist} onChange={(e) => setTgtDist(e.target.value)} />
                  </Field>
                  <Field label="Target time (min)" htmlFor="tp-ttime">
                    <Input id="tp-ttime" type="number" step="0.5" placeholder="28" value={tgtTime} onChange={(e) => setTgtTime(e.target.value)} />
                  </Field>
                </div>
              )}

              <div className="flex justify-end">
                <Button type="submit" loading={generate.isPending}>
                  <Sparkles aria-hidden />
                  Generate AI Plan
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>

        {plansQuery.isPending ? (
          <div className="space-y-4">
            <Skeleton className="h-32" />
            <Skeleton className="h-64" />
          </div>
        ) : plansQuery.isError ? (
          <EmptyState
            icon={CalendarDays}
            title="Could not load training plans"
            description={getErrorMessage(plansQuery.error)}
            action={<Button variant="outline" onClick={() => void plansQuery.refetch()}>Try again</Button>}
          />
        ) : !activePlan ? (
          <EmptyState
            icon={CalendarDays}
            title="No training plans yet"
            description="Enter a goal above to generate your first sports-science training schedule."
          />
        ) : (
          <div className="space-y-6">
            {plans.length > 1 && (
              <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Saved plans:</span>
                {plans.map((p) => (
                  <Button
                    key={p.id}
                    size="sm"
                    variant={p.id === activePlan.id ? 'default' : 'outline'}
                    onClick={() => setSelectedPlanId(p.id)}
                  >
                    {p.goal_description}
                  </Button>
                ))}
              </div>
            )}

            <GoalProgressCard plan={activePlan} />

            {/* AI Coaching Explanation Box */}
            <Card className="border-primary/25 bg-accent/25">
              <CardHeader className="pb-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <CardTitle className="flex items-center gap-2 text-base">
                    <Sparkles className="size-4 text-primary" aria-hidden />
                    AI Coach Explanation
                  </CardTitle>
                  <Badge variant="success">&le; 10% Weekly Progression Verified</Badge>
                </div>
              </CardHeader>
              <CardContent>
                <p className="whitespace-pre-line text-sm leading-relaxed text-foreground/90">{activePlan.ai_explanation}</p>
              </CardContent>
            </Card>

            {/* Weekly Calendar Cards */}
            <div className="space-y-4">
              {weeks.map((week) => (
                <Card key={week.weekNumber}>
                  <CardHeader className="pb-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <CardTitle className="text-lg">Week {week.weekNumber}</CardTitle>
                      <div className="flex flex-wrap items-center gap-2 text-xs">
                        <Badge variant="outline" className="tabular-nums">
                          {week.totalKm} km total
                        </Badge>
                        <Badge variant="outline" className="tabular-nums">
                          {formatMinutes(week.totalMin)}
                        </Badge>
                        {week.volumeChangePct !== null && (
                          <Badge variant={week.volumeChangePct <= 10 ? 'success' : 'warning'} className="tabular-nums">
                            {week.volumeChangePct >= 0 ? `+${week.volumeChangePct}%` : `${week.volumeChangePct}%`} vs W{week.weekNumber - 1}
                          </Badge>
                        )}
                      </div>
                    </div>
                  </CardHeader>
                  <CardContent>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7">
                      {week.days.map((detail) => (
                        <DayCell
                          key={detail.id}
                          detail={detail}
                          isPending={toggle.isPending && togglingId === detail.id}
                          onToggle={handleToggle}
                        />
                      ))}
                    </div>
                  </CardContent>
                </Card>
              ))}
            </div>
          </div>
        )}
      </div>
    </>
  )
}
