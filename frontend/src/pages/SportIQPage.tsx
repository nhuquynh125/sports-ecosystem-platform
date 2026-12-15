import { Activity, Plus } from 'lucide-react'
import { useState } from 'react'
import { getErrorMessage } from '@/api/client'
import { formatMinutes, formatPace, useGoals, useSportIQSummary } from '@/api/sportiq'
import { useSports } from '@/api/sports'
import { EmptyState } from '@/components/EmptyState'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Select } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { CreateGoalModal, GoalsPanel } from '@/components/GoalsPanel'
import { LogWorkoutModal } from '@/components/LogWorkoutModal'
import { PaceChart, VolumeChart } from '@/components/SportIQcharts'
import { SportIQTabs } from '@/components/SportIQTabs'
import { WorkoutHistory } from '@/components/WorkoutHistory'

function Kpi({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <Card>
      <CardContent className="p-5">
        <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{label}</p>
        <p className="mt-1 text-3xl font-semibold tabular-nums">{value}</p>
        {sub && <p className="mt-0.5 text-xs text-muted-foreground">{sub}</p>}
      </CardContent>
    </Card>
  )
}

export function SportIQPage() {
  const sports = useSports()
  const [sportFilter, setSportFilter] = useState('')
  const sportId = sportFilter ? Number(sportFilter) : undefined
  const [logOpen, setLogOpen] = useState(false)
  const [goalOpen, setGoalOpen] = useState(false)

  const summary = useSportIQSummary(sportId)
  const goals = useGoals({ sport_id: sportId, page_size: 100 })

  const goalItems = goals.data?.items ?? []
  const activeGoals = goalItems.filter((g) => g.status === 'active')
  const completedGoals = goalItems.filter((g) => g.status === 'completed').length
  const avgActive = activeGoals.length > 0 ? Math.round(activeGoals.reduce((s, g) => s + g.progress_pct, 0) / activeGoals.length) : 0

  const data = summary.data
  const week = data?.weekly_volume.at(-1)
  const rest = data?.rest_days.last_14_days

  return (
    <>
      <PageHeader
        title="SportIQ"
        description="Log training, follow your pace and volume, and track goals."
        actions={
          <>
            <Select value={sportFilter} onChange={(e) => setSportFilter(e.target.value)} aria-label="Filter by sport" className="w-[150px]">
              <option value="">All sports</option>
              {(sports.data ?? []).map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </Select>
            <Button onClick={() => setLogOpen(true)}>
              <Plus aria-hidden />
              Log workout
            </Button>
          </>
        }
      />
      <SportIQTabs />

      {summary.isPending ? (
        <div className="space-y-6">
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {[0, 1, 2, 3].map((i) => (
              <Skeleton key={i} className="h-28" />
            ))}
          </div>
          <Skeleton className="h-72" />
        </div>
      ) : summary.isError || !data ? (
        <EmptyState
          icon={Activity}
          title="Could not load SportIQ"
          description={getErrorMessage(summary.error)}
          action={<Button variant="outline" onClick={() => void summary.refetch()}>Try again</Button>}
        />
      ) : (
        <div className="space-y-6">
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Kpi label="Average pace" value={data.metrics.avg_pace_min_per_km != null ? `${formatPace(data.metrics.avg_pace_min_per_km)} /km` : 'â€”'} sub="Last 30 days, runs only" />
            <Kpi label="This week" value={`${Math.round((week?.distance_km ?? 0) * 10) / 10} km`} sub={`${formatMinutes(week?.duration_minutes ?? 0)} Â· ${week?.sessions ?? 0} sessions`} />
            <Kpi label="Rest days" value={rest ? `${rest.rest_days} / ${rest.window_days}` : 'â€”'} sub={rest ? `${rest.training_days} training days in the last ${rest.window_days}` : undefined} />
            <Kpi
              label="Goals"
              value={goalItems.length === 0 ? 'â€”' : `${completedGoals} / ${goalItems.length}`}
              sub={activeGoals.length > 0 ? `${activeGoals.length} active Â· avg ${avgActive}% done` : 'completed'}
            />
          </div>

          <div className="grid gap-6 lg:grid-cols-2">
            <Card>
              <CardHeader>
                <CardTitle>Pace progression</CardTitle>
                <p className="text-xs text-muted-foreground">min/km per run Â· higher on the chart = faster</p>
              </CardHeader>
              <CardContent>
                <PaceChart points={data.pace_trend} />
              </CardContent>
            </Card>
            <Card>
              <CardHeader>
                <CardTitle>Weekly training volume</CardTitle>
                <p className="text-xs text-muted-foreground">Last 8 weeks, Monday to Sunday</p>
              </CardHeader>
              <CardContent>
                <VolumeChart weeks={data.weekly_volume} />
              </CardContent>
            </Card>
          </div>

          <div className="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
            <GoalsPanel query={goals} onCreate={() => setGoalOpen(true)} />
            <div>
              <h2 className="mb-3 font-display text-xl font-semibold uppercase tracking-wide">Workout history</h2>
              <WorkoutHistory sportId={sportId} />
            </div>
          </div>
        </div>
      )}

      <LogWorkoutModal open={logOpen} onOpenChange={setLogOpen} sports={sports.data ?? []} defaultSportId={sportId} />
      <CreateGoalModal open={goalOpen} onOpenChange={setGoalOpen} sports={sports.data ?? []} defaultSportId={sportId} />
    </>
  )
}