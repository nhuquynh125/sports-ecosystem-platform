import { Activity, Award, MapPin, Shield, Trophy, Users } from 'lucide-react'
import { Link } from 'react-router-dom'
import type { UserMetricSummary, UserTeamSummary, UserTournamentSummary } from '@/api/types'
import { EmptyState } from '@/components/EmptyState'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { useAuth } from '@/hooks/use-auth'

function MetricCard({ label, value, hint }: { label: string; value: string | number; hint?: string }) {
  return (
    <div className="rounded-lg border bg-card p-4">
      <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{label}</p>
      <p className="mt-1 font-display text-2xl font-bold tracking-tight">{value}</p>
      {hint && <p className="mt-0.5 text-xs text-muted-foreground">{hint}</p>}
    </div>
  )
}

function registrationBadge(status: string) {
  if (status === 'approved') return <Badge variant="success">Approved</Badge>
  if (status === 'rejected') return <Badge variant="destructive">Rejected</Badge>
  return <Badge variant="warning">Pending</Badge>
}

function tournamentStatusBadge(status: string) {
  if (status === 'ongoing') return <Badge variant="highlight">Ongoing</Badge>
  if (status === 'completed') return <Badge variant="secondary">Completed</Badge>
  if (status === 'cancelled') return <Badge variant="destructive">Cancelled</Badge>
  return <Badge variant="outline" className="capitalize">{status.replace('_', ' ')}</Badge>
}

export function CareerTab() {
  const { user } = useAuth()
  if (!user) return null

  const teams: UserTeamSummary[] = user.teams ?? []
  const tournaments: UserTournamentSummary[] = user.tournaments ?? []
  const metrics = user.performance_metrics
  const overall: UserMetricSummary = metrics?.overall ?? {
    sport_id: null,
    sport_name: null,
    sport_slug: null,
    matches_played: 0,
    wins: 0,
    win_rate: 0,
    goals_or_points: 0,
    avg_pace_min_per_km: null,
    weekly_distance_km: 0,
    elo_rating: 1000,
  }
  const bySport: UserMetricSummary[] = metrics?.by_sport ?? []

  return (
    <div className="space-y-6">
      {/* Performance Metrics Summary */}
      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
          <div>
            <CardTitle className="flex items-center gap-2">
              <Activity className="size-5 text-primary" aria-hidden />
              Performance metrics summary
            </CardTitle>
            <CardDescription>Aggregated from your completed SportHub matches, SportArena tournaments, and SportIQ workouts.</CardDescription>
          </div>
          <Button asChild variant="outline" size="sm">
            <Link to="/sportiq">Open SportIQ</Link>
          </Button>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <MetricCard label="Matches played" value={overall.matches_played} />
            <MetricCard label="Wins" value={overall.wins} hint={`${overall.win_rate}% win rate`} />
            <MetricCard label="Goals / Points" value={overall.goals_or_points} />
            <MetricCard label="ELO rating" value={overall.elo_rating} />
            <MetricCard
              label="Weekly distance"
              value={`${overall.weekly_distance_km} km`}
              hint={overall.avg_pace_min_per_km ? `Avg pace ${overall.avg_pace_min_per_km} min/km` : 'No recent pace'}
            />
          </div>

          {bySport.length > 0 && (
            <div className="overflow-x-auto rounded-lg border">
              <table className="w-full text-sm">
                <thead className="bg-muted/50 text-left text-xs uppercase text-muted-foreground">
                  <tr>
                    <th className="px-4 py-2.5">Sport</th>
                    <th className="px-4 py-2.5 text-right">Matches</th>
                    <th className="px-4 py-2.5 text-right">Wins</th>
                    <th className="px-4 py-2.5 text-right">Win rate</th>
                    <th className="px-4 py-2.5 text-right">Goals / Pts</th>
                    <th className="px-4 py-2.5 text-right">ELO</th>
                  </tr>
                </thead>
                <tbody className="divide-y">
                  {bySport.map((row) => (
                    <tr key={row.sport_id ?? row.sport_name} className="hover:bg-muted/30">
                      <td className="px-4 py-2.5 font-medium">{row.sport_name ?? 'Sport'}</td>
                      <td className="px-4 py-2.5 text-right tabular-nums">{row.matches_played}</td>
                      <td className="px-4 py-2.5 text-right tabular-nums">{row.wins}</td>
                      <td className="px-4 py-2.5 text-right tabular-nums">{row.win_rate}%</td>
                      <td className="px-4 py-2.5 text-right tabular-nums">{row.goals_or_points}</td>
                      <td className="px-4 py-2.5 text-right font-semibold tabular-nums">{row.elo_rating}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>

      {/* Joined SportArena Teams */}
      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
          <div>
            <CardTitle className="flex items-center gap-2">
              <Shield className="size-5 text-primary" aria-hidden />
              Joined teams ({teams.length})
            </CardTitle>
            <CardDescription>SportArena squads you captain or play for.</CardDescription>
          </div>
          <Button asChild variant="outline" size="sm">
            <Link to="/teams">Browse teams</Link>
          </Button>
        </CardHeader>
        <CardContent>
          {teams.length === 0 ? (
            <EmptyState
              icon={Users}
              title="No teams yet"
              description="Join an existing SportArena squad or create your own."
              action={
                <Button asChild size="sm">
                  <Link to="/teams">Explore teams</Link>
                </Button>
              }
            />
          ) : (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {teams.map((team) => (
                <Link
                  key={team.id}
                  to={`/teams/${team.id}`}
                  className="group flex flex-col justify-between rounded-lg border p-4 transition-shadow hover:shadow-md"
                >
                  <div className="space-y-2">
                    <div className="flex items-start justify-between gap-2">
                      <h3 className="font-semibold group-hover:text-primary">{team.name}</h3>
                      <Badge variant={team.role === 'captain' ? 'highlight' : 'secondary'} className="capitalize">
                        {team.role}
                      </Badge>
                    </div>
                    <div className="flex flex-wrap gap-1.5">
                      {team.sport && <Badge variant="outline">{team.sport.name}</Badge>}
                    </div>
                  </div>
                  <div className="mt-3 flex items-center justify-between text-xs text-muted-foreground">
                    <span className="flex items-center gap-1">
                      <Users className="size-3.5" aria-hidden />
                      {team.member_count} member{team.member_count === 1 ? '' : 's'}
                    </span>
                    {team.city && (
                      <span className="flex items-center gap-1">
                        <MapPin className="size-3.5" aria-hidden />
                        {team.city}
                      </span>
                    )}
                  </div>
                </Link>
              ))}
            </div>
          )}
        </CardContent>
      </Card>

      {/* Tournament History */}
      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
          <div>
            <CardTitle className="flex items-center gap-2">
              <Trophy className="size-5 text-primary" aria-hidden />
              Tournament history ({tournaments.length})
            </CardTitle>
            <CardDescription>SportArena competitions entered by your teams.</CardDescription>
          </div>
          <Button asChild variant="outline" size="sm">
            <Link to="/tournaments">Browse tournaments</Link>
          </Button>
        </CardHeader>
        <CardContent>
          {tournaments.length === 0 ? (
            <EmptyState
              icon={Award}
              title="No tournament entries yet"
              description="Once one of your teams registers for a SportArena tournament, it will appear here."
              action={
                <Button asChild size="sm">
                  <Link to="/tournaments">View tournaments</Link>
                </Button>
              }
            />
          ) : (
            <div className="divide-y rounded-lg border">
              {tournaments.map((t) => (
                <div key={`${t.id}-${t.team_id}`} className="flex flex-wrap items-center justify-between gap-3 p-4">
                  <div className="min-w-0 space-y-1">
                    <div className="flex flex-wrap items-center gap-2">
                      <Link to={`/tournaments/${t.id}`} className="font-semibold hover:text-primary hover:underline">
                        {t.name}
                      </Link>
                      {t.sport && <Badge variant="outline">{t.sport.name}</Badge>}
                      {tournamentStatusBadge(t.status)}
                    </div>
                    <p className="text-xs text-muted-foreground">
                      Team: <span className="font-medium text-foreground">{t.team_name ?? `#${t.team_id}`}</span>
                      {t.start_date && ` Â· ${t.start_date}${t.end_date ? ` â†’ ${t.end_date}` : ''}`}
                    </p>
                  </div>
                  <div className="flex items-center gap-2">
                    {registrationBadge(t.registration_status)}
                    <Button asChild variant="ghost" size="sm">
                      <Link to={`/tournaments/${t.id}`}>Open</Link>
                    </Button>
                  </div>
                </div>
              ))}
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  )
}
