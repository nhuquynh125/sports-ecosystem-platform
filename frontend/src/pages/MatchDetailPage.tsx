import { ArrowLeft, CalendarCheck2, CalendarDays, CheckCircle2, MapPin, Star, Users } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { getErrorMessage } from '@/api/client'
import { useJoinMatch, useLeaveMatch, useMatch, useUpdateMatch } from '@/api/sporthub'
import { EmptyState } from '@/components/EmptyState'
import { PageHeader } from '@/components/PageHeader'
import { UserAvatar } from '@/components/UserAvatar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { useAuth } from '@/hooks/use-auth'
import { toast } from '@/lib/toast'
import { LEVEL_VARIANT, formatWhen } from '@/lib/match-utils'
import { MatchChat } from '@/components/MatchChat'
import { RatePlayersModal } from '@/components/RatePlayersModal'
import { SmartMatchPanel } from '@/components/SmartMatchPanel'

export function MatchDetailPage() {
  const { id } = useParams<{ id: string }>()
  const matchId = Number(id)
  const navigate = useNavigate()
  const { user, hasRole } = useAuth()
  const query = useMatch(matchId)
  const join = useJoinMatch(matchId)
  const leave = useLeaveMatch(matchId)
  const updateMatch = useUpdateMatch(matchId)
  const [ratingOpen, setRatingOpen] = useState(false)

  if (query.isPending) return <Skeleton className="h-96" />
  if (query.isError || !query.data) {
    return (
      <EmptyState
        icon={Users}
        title="Match not found"
        description={query.isError ? getErrorMessage(query.error) : 'It may have been removed.'}
        action={<Button asChild><Link to="/matches">Back to matches</Link></Button>}
      />
    )
  }

  const match = query.data
  const meId = user?.id ?? 0
  const isHost = match.host_id === meId
  const canManage = isHost || hasRole('admin')
  const joined = isHost || (match.players?.some((p) => p.user.id === meId) ?? false)
  const spotsLeft = Math.max(match.max_players - match.current_players, 0)
  const canJoin = !joined && match.status === 'open' && spotsLeft > 0
  const canLeave = joined && !isHost && match.status !== 'completed' && match.status !== 'cancelled'
  const canComplete = canManage && (match.status === 'open' || match.status === 'full' || match.status === 'ongoing')
  const canRate = joined && match.status === 'completed'
  const roster = match.players ?? []

  return (
    <>
      <div className="mb-4">
        <Button variant="ghost" size="sm" onClick={() => navigate(-1)}>
          <ArrowLeft aria-hidden />
          Back
        </Button>
      </div>

      <PageHeader
        title={match.title ?? `${match.sport_name} pickup`}
        description={match.host ? `Hosted by ${match.host.full_name}` : undefined}
        actions={
          <>
            {canJoin && (
              <Button
                loading={join.isPending}
                onClick={() => join.mutate(undefined, { onSuccess: () => toast.success('You joined the match') })}
              >
                Join match
              </Button>
            )}
            {canLeave && (
              <Button
                variant="outline"
                loading={leave.isPending}
                onClick={() => leave.mutate(undefined, { onSuccess: () => toast.info('You left the match') })}
              >
                Leave
              </Button>
            )}
            {canComplete && (
              <Button
                variant="outline"
                loading={updateMatch.isPending}
                onClick={() =>
                  updateMatch.mutate(
                    { status: 'completed' },
                    { onSuccess: () => toast.success('Match marked as completed', 'Participant metrics have been updated.') },
                  )
                }
              >
                <CheckCircle2 aria-hidden />
                Mark completed
              </Button>
            )}
            {canRate && (
              <Button variant="outline" onClick={() => setRatingOpen(true)}>
                <Star aria-hidden />
                Rate players
              </Button>
            )}
            {isHost && <Badge variant="highlight">You are the host</Badge>}
          </>
        }
      />

      <div className="grid gap-6 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div className="space-y-6">
          <Card>
            <CardContent className="space-y-3 pt-5 text-sm">
              <div className="flex flex-wrap gap-1.5">
                <Badge variant="outline">{match.sport_name}</Badge>
                <Badge variant={LEVEL_VARIANT[match.skill_level] ?? 'secondary'} className="capitalize">
                  {match.skill_level}
                </Badge>
                <Badge variant={match.status === 'open' ? 'success' : 'secondary'} className="capitalize">
                  {match.status}
                </Badge>
                {match.booking && (
                  <Badge variant="highlight" className="gap-1">
                    <CalendarCheck2 className="size-3" aria-hidden />
                    Booked Court Â· {match.booking.venue_name ?? 'Venue'}
                    {match.booking.court_name ? ` Â· ${match.booking.court_name}` : ''}
                    {match.booking.time_slot ? ` (${match.booking.time_slot})` : ''}
                  </Badge>
                )}
              </div>
              <p className="flex items-center gap-2">
                <CalendarDays className="size-4 text-muted-foreground" aria-hidden />
                {formatWhen(match.match_date, match.time_slot)}
              </p>
              <p className="flex items-center gap-2">
                <MapPin className="size-4 text-muted-foreground" aria-hidden />
                {match.area}
              </p>
              <p className="flex items-center gap-2">
                <Users className="size-4 text-muted-foreground" aria-hidden />
                {match.current_players} / {match.max_players} players
                {spotsLeft > 0 && match.status === 'open' && ` Â· ${spotsLeft} open`}
              </p>

              {match.booking && (
                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-primary/25 bg-primary/5 p-3">
                  <div className="flex items-start gap-2.5">
                    <CalendarCheck2 className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden />
                    <div className="space-y-0.5 text-xs">
                      <p className="font-semibold text-foreground">
                        {match.booking.venue_name}
                        {match.booking.court_name ? ` â€” ${match.booking.court_name}` : ''}
                      </p>
                      <p className="text-muted-foreground">
                        {match.booking.booking_code} Â· {formatWhen(match.booking.booking_date, match.booking.time_slot)}
                        {match.booking.venue_address ? ` Â· ${match.booking.venue_address}` : ''}
                      </p>
                    </div>
                  </div>
                  {match.booking.venue_id && (
                    <Button asChild size="sm" variant="outline">
                      <Link to={`/venues/${match.booking.venue_id}`}>View venue</Link>
                    </Button>
                  )}
                </div>
              )}

              {match.description && <p className="whitespace-pre-wrap border-t pt-3 text-muted-foreground">{match.description}</p>}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>Players ({match.current_players})</CardTitle>
            </CardHeader>
            <CardContent>
              {match.players === null ? (
                <p className="text-sm text-muted-foreground">
                  {match.host ? `${match.host.full_name} and ${Math.max(match.current_players - 1, 0)} other(s)` : `${match.current_players} joined`}
                </p>
              ) : roster.length === 0 ? (
                <p className="text-sm text-muted-foreground">Nobody has joined yet.</p>
              ) : (
                <ul className="grid gap-3 sm:grid-cols-2">
                  {roster.map((p) => (
                    <li key={p.user.id} className="flex items-center gap-3">
                      <UserAvatar name={p.user.full_name} src={p.user.avatar_url} />
                      <span className="min-w-0 flex-1 truncate text-sm font-medium">{p.user.full_name}</span>
                      {p.user.id === match.host_id && <Badge variant="highlight">Host</Badge>}
                    </li>
                  ))}
                </ul>
              )}
            </CardContent>
          </Card>

          {joined ? (
            <MatchChat roomId={match.chat_room_id} meId={meId} />
          ) : (
            <Card>
              <CardContent className="py-8 text-center text-sm text-muted-foreground">Join the match to open the team chat.</CardContent>
            </Card>
          )}
        </div>

        <div>
          <SmartMatchPanel match={match} canInvite={isHost || hasRole('admin')} />
        </div>
      </div>

      <RatePlayersModal match={ratingOpen ? match : null} meId={meId} onClose={() => setRatingOpen(false)} />
    </>
  )
}
