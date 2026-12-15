import {
  Activity,
  BarChart3,
  CalendarCheck2,
  Layers,
  RefreshCw,
  Swords,
  Trophy,
  Users,
} from 'lucide-react'
import {
  useAdminAnalytics,
  type ModuleAdoptionItem,
  type RoleCountItem,
  type StatusCountItem,
  type WeeklyBookingPoint,
  type WeeklyMatchPoint,
} from '@/api/admin'
import { getErrorMessage } from '@/api/client'
import { EmptyState } from '@/components/EmptyState'
import { PageHeader } from '@/components/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'

const CHART_W = 560
const CHART_H = 220
const PAD = { l: 42, r: 16, t: 18, b: 30 }
const INNER_W = CHART_W - PAD.l - PAD.r
const INNER_H = CHART_H - PAD.t - PAD.b

const ROLE_COLORS: Record<string, string> = {
  player: 'hsl(var(--primary))',
  coach: '#0ea5e9',
  organizer: '#f59e0b',
  venue_owner: '#10b981',
  admin: '#8b5cf6',
}

function formatVND(price: number): string {
  return new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 }).format(price)
}

function KpiCard({
  icon: Icon,
  label,
  value,
  sub,
}: {
  icon: typeof Users
  label: string
  value: string | number
  sub: string
}) {
  return (
    <Card>
      <CardContent className="pt-5">
        <div className="flex items-start justify-between gap-3">
          <div>
            <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{label}</p>
            <p className="mt-1 font-display text-3xl font-bold tracking-tight tabular-nums">{value}</p>
            <p className="mt-1 text-xs text-muted-foreground">{sub}</p>
          </div>
          <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
            <Icon className="size-5" aria-hidden />
          </span>
        </div>
      </CardContent>
    </Card>
  )
}

function BookingsPerWeekChart({ weeks }: { weeks: WeeklyBookingPoint[] }) {
  if (weeks.length === 0) {
    return <p className="py-12 text-center text-sm text-muted-foreground">No booking data yet.</p>
  }
  const max = Math.max(...weeks.map((w) => w.count), 1)
  const slot = INNER_W / weeks.length
  const barW = Math.min(26, slot * 0.45)

  return (
    <div className="space-y-2">
      <div className="flex items-center justify-end gap-4 text-xs text-muted-foreground">
        <span className="flex items-center gap-1.5">
          <span className="inline-block size-2.5 rounded-sm bg-primary/35" aria-hidden /> Total
        </span>
        <span className="flex items-center gap-1.5">
          <span className="inline-block size-2.5 rounded-sm bg-primary" aria-hidden /> Confirmed
        </span>
      </div>
      <svg viewBox={`0 0 ${CHART_W} ${CHART_H}`} className="h-auto w-full text-muted-foreground" role="img" aria-label="Bookings per week chart">
        {[0, 0.5, 1].map((f) => {
          const y = PAD.t + INNER_H * (1 - f)
          return (
            <g key={f}>
              <line x1={PAD.l} x2={CHART_W - PAD.r} y1={y} y2={y} stroke="hsl(var(--border))" />
              <text x={PAD.l - 6} y={y + 4} textAnchor="end" fontSize="11" fill="currentColor">
                {Math.round(max * f)}
              </text>
            </g>
          )
        })}
        {weeks.map((w, i) => {
          const cx = PAD.l + slot * i + slot / 2
          const totalH = (w.count / max) * INNER_H
          const confH = (w.confirmed / max) * INNER_H
          return (
            <g key={w.week_start}>
              <rect
                x={cx - barW / 2}
                y={PAD.t + INNER_H - totalH}
                width={barW}
                height={Math.max(totalH, 0)}
                rx="3"
                fill="hsl(var(--primary) / 0.3)"
              >
                <title>{`Week ${w.week_start}: ${w.count} total, ${w.confirmed} confirmed (${formatVND(w.revenue)})`}</title>
              </rect>
              <rect
                x={cx - barW / 2}
                y={PAD.t + INNER_H - confH}
                width={barW}
                height={Math.max(confH, 0)}
                rx="3"
                fill="hsl(var(--primary))"
              >
                <title>{`Week ${w.week_start}: ${w.confirmed} confirmed (${formatVND(w.revenue)})`}</title>
              </rect>
              <text x={cx} y={CHART_H - 8} textAnchor="middle" fontSize="11" fill="currentColor">
                {w.label}
              </text>
            </g>
          )
        })}
      </svg>
    </div>
  )
}

function MatchesPerWeekChart({ weeks }: { weeks: WeeklyMatchPoint[] }) {
  if (weeks.length === 0) {
    return <p className="py-12 text-center text-sm text-muted-foreground">No match data yet.</p>
  }
  const max = Math.max(...weeks.map((w) => w.count), 1)
  const x = (i: number) => PAD.l + (weeks.length === 1 ? INNER_W / 2 : (i * INNER_W) / (weeks.length - 1))
  const y = (v: number) => PAD.t + INNER_H - (v / max) * INNER_H
  const line = weeks.map((w, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(w.count).toFixed(1)}`).join(' ')
  const area = `${line} L${x(weeks.length - 1).toFixed(1)},${PAD.t + INNER_H} L${x(0).toFixed(1)},${PAD.t + INNER_H} Z`

  return (
    <svg viewBox={`0 0 ${CHART_W} ${CHART_H}`} className="h-auto w-full text-muted-foreground" role="img" aria-label="Matches created per week chart">
      {[0, 0.5, 1].map((f) => {
        const py = PAD.t + INNER_H * (1 - f)
        return (
          <g key={f}>
            <line x1={PAD.l} x2={CHART_W - PAD.r} y1={py} y2={py} stroke="hsl(var(--border))" />
            <text x={PAD.l - 6} y={py + 4} textAnchor="end" fontSize="11" fill="currentColor">
              {Math.round(max * f)}
            </text>
          </g>
        )
      })}
      <path d={area} fill="hsl(var(--primary) / 0.14)" />
      <path d={line} fill="none" stroke="hsl(var(--primary))" strokeWidth="2.5" strokeLinejoin="round" />
      {weeks.map((w, i) => (
        <g key={w.week_start}>
          <circle cx={x(i)} cy={y(w.count)} r="4" fill="hsl(var(--primary))">
            <title>{`Week ${w.week_start}: ${w.count} match${w.count === 1 ? '' : 'es'}`}</title>
          </circle>
          <text x={x(i)} y={CHART_H - 8} textAnchor="middle" fontSize="11" fill="currentColor">
            {w.label}
          </text>
        </g>
      ))}
    </svg>
  )
}

function UsersByRoleChart({ roles }: { roles: RoleCountItem[] }) {
  const total = roles.reduce((acc, r) => acc + r.count, 0)
  const max = Math.max(...roles.map((r) => r.count), 1)

  return (
    <div className="space-y-3">
      {roles.map((item) => {
        const pct = total > 0 ? Math.round((item.count / total) * 100) : 0
        const barPct = Math.round((item.count / max) * 100)
        const color = ROLE_COLORS[item.role] ?? 'hsl(var(--primary))'
        return (
          <div key={item.role} className="space-y-1">
            <div className="flex items-center justify-between text-sm">
              <span className="font-medium">{item.label}</span>
              <span className="tabular-nums text-muted-foreground">
                <strong className="text-foreground">{item.count}</strong> ({pct}%)
              </span>
            </div>
            <div className="h-2.5 overflow-hidden rounded-full bg-muted">
              <div
                className="h-full rounded-full transition-all"
                style={{ width: `${barPct}%`, backgroundColor: color }}
              />
            </div>
          </div>
        )
      })}
    </div>
  )
}

function ModuleAdoptionChart({ modules }: { modules: ModuleAdoptionItem[] }) {
  const maxUsers = Math.max(...modules.map((m) => m.active_users), 1)
  const maxRecords = Math.max(...modules.map((m) => m.records), 1)

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-end gap-4 text-xs text-muted-foreground">
        <span className="flex items-center gap-1.5">
          <span className="inline-block size-2.5 rounded-sm bg-primary" aria-hidden /> Active users
        </span>
        <span className="flex items-center gap-1.5">
          <span className="inline-block size-2.5 rounded-sm bg-sky-500" aria-hidden /> Total records
        </span>
      </div>
      <div className="space-y-3.5">
        {modules.map((m) => {
          const userW = Math.round((m.active_users / maxUsers) * 100)
          const recW = Math.round((m.records / maxRecords) * 100)
          return (
            <div key={m.key} className="rounded-lg border p-3 space-y-2">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                  <span className="font-semibold text-sm">{m.module}</span>
                  <span className="ml-2 text-xs text-muted-foreground">{m.description}</span>
                </div>
                <div className="flex items-center gap-2 text-xs tabular-nums">
                  <Badge variant="outline">{m.active_users} users</Badge>
                  <Badge variant="secondary">{m.records} records</Badge>
                </div>
              </div>
              <div className="space-y-1.5">
                <div className="h-2 overflow-hidden rounded-full bg-muted" title={`${m.active_users} active users`}>
                  <div className="h-full rounded-full bg-primary" style={{ width: `${userW}%` }} />
                </div>
                <div className="h-2 overflow-hidden rounded-full bg-muted" title={`${m.records} records`}>
                  <div className="h-full rounded-full bg-sky-500" style={{ width: `${recW}%` }} />
                </div>
              </div>
            </div>
          )
        })}
      </div>
    </div>
  )
}

function StatusPills({ title, items }: { title: string; items: StatusCountItem[] }) {
  return (
    <div>
      <p className="mb-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">{title}</p>
      {items.length === 0 ? (
        <p className="text-xs text-muted-foreground">No records yet.</p>
      ) : (
        <div className="flex flex-wrap gap-2">
          {items.map((item) => (
            <div key={item.status} className="flex items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs">
              <span className="capitalize text-muted-foreground">{item.status.replace('_', ' ')}</span>
              <span className="font-semibold tabular-nums">{item.count}</span>
            </div>
          ))}
        </div>
      )}
    </div>
  )
}

export function AdminAnalyticsPage() {
  const query = useAdminAnalytics()

  if (query.isPending) {
    return (
      <>
        <PageHeader title="Platform Analytics" description="Cross-module activity, bookings, matches, and user distribution." />
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {[0, 1, 2, 3].map((i) => (
            <Skeleton key={i} className="h-28" />
          ))}
        </div>
        <div className="mt-6 grid gap-6 lg:grid-cols-2">
          <Skeleton className="h-72" />
          <Skeleton className="h-72" />
        </div>
      </>
    )
  }

  if (query.isError || !query.data) {
    return (
      <>
        <PageHeader title="Platform Analytics" description="Cross-module activity, bookings, matches, and user distribution." />
        <EmptyState
          icon={BarChart3}
          title="Could not load analytics"
          description={query.isError ? getErrorMessage(query.error) : 'No data available.'}
          action={
            <Button variant="outline" onClick={() => void query.refetch()}>
              Try again
            </Button>
          }
        />
      </>
    )
  }

  const { summary, users_by_role, bookings_per_week, matches_per_week, matches_by_status, tournaments_by_status, module_adoption } =
    query.data

  return (
    <>
      <PageHeader
        title="Platform Analytics"
        description="Real-time metrics across CourtBook, SportArena, SportHub, SportIQ, SportScout, and Football Manager."
        actions={
          <Button variant="outline" size="sm" onClick={() => void query.refetch()} loading={query.isFetching}>
            <RefreshCw aria-hidden />
            Refresh
          </Button>
        }
      />

      {/* Primary KPIs */}
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <KpiCard
          icon={Users}
          label="Total users"
          value={summary.total_users}
          sub={`${summary.active_users} active accounts`}
        />
        <KpiCard
          icon={CalendarCheck2}
          label="Court bookings"
          value={summary.total_bookings}
          sub={`${summary.confirmed_bookings} confirmed Â· ${formatVND(summary.total_booking_revenue)}`}
        />
        <KpiCard
          icon={Swords}
          label="Pickup matches"
          value={summary.matches_created}
          sub={`${summary.completed_matches} completed`}
        />
        <KpiCard
          icon={Trophy}
          label="Active tournaments"
          value={summary.active_tournaments}
          sub={`${summary.total_tournaments} total Â· ${summary.total_teams} teams`}
        />
      </div>

      {/* Secondary Module Counts */}
      <Card className="mt-4 bg-muted/40 shadow-none">
        <CardContent className="grid gap-4 py-4 sm:grid-cols-4">
          <div className="flex items-center gap-3">
            <Activity className="size-4 text-primary" aria-hidden />
            <div>
              <p className="text-xs text-muted-foreground">SportIQ workouts</p>
              <p className="font-semibold tabular-nums">{summary.total_workouts}</p>
            </div>
          </div>
          <div className="flex items-center gap-3">
            <Layers className="size-4 text-primary" aria-hidden />
            <div>
              <p className="text-xs text-muted-foreground">AI training plans</p>
              <p className="font-semibold tabular-nums">{summary.total_training_plans}</p>
            </div>
          </div>
          <div className="flex items-center gap-3">
            <BarChart3 className="size-4 text-primary" aria-hidden />
            <div>
              <p className="text-xs text-muted-foreground">Scouting reports</p>
              <p className="font-semibold tabular-nums">{summary.total_scouting_reports}</p>
            </div>
          </div>
          <div className="flex items-center gap-3">
            <Trophy className="size-4 text-primary" aria-hidden />
            <div>
              <p className="text-xs text-muted-foreground">FM Lite clubs</p>
              <p className="font-semibold tabular-nums">{summary.total_clubs}</p>
            </div>
          </div>
        </CardContent>
      </Card>

      {/* Weekly Trends */}
      <div className="mt-6 grid gap-6 lg:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle>Bookings per week</CardTitle>
            <CardDescription>Last 8 weeks of CourtBook reservations (total vs confirmed).</CardDescription>
          </CardHeader>
          <CardContent>
            <BookingsPerWeekChart weeks={bookings_per_week} />
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Matches created per week</CardTitle>
            <CardDescription>Last 8 weeks of SportHub pickup matches created.</CardDescription>
          </CardHeader>
          <CardContent>
            <MatchesPerWeekChart weeks={matches_per_week} />
          </CardContent>
        </Card>
      </div>

      {/* Role Distribution & Module Adoption */}
      <div className="mt-6 grid gap-6 lg:grid-cols-5">
        <Card className="lg:col-span-2">
          <CardHeader>
            <CardTitle>Users by role</CardTitle>
            <CardDescription>Role assignments across the platform.</CardDescription>
          </CardHeader>
          <CardContent className="space-y-6">
            <UsersByRoleChart roles={users_by_role} />
            <div className="space-y-4 border-t pt-4">
              <StatusPills title="Matches by status" items={matches_by_status} />
              <StatusPills title="Tournaments by status" items={tournaments_by_status} />
            </div>
          </CardContent>
        </Card>

        <Card className="lg:col-span-3">
          <CardHeader>
            <CardTitle>Module adoption</CardTitle>
            <CardDescription>Unique active participants and records across all 6 modules.</CardDescription>
          </CardHeader>
          <CardContent>
            <ModuleAdoptionChart modules={module_adoption} />
          </CardContent>
        </Card>
      </div>
    </>
  )
}
