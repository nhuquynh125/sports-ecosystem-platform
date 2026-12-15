import { useEffect } from 'react'
import { useSearchParams } from 'react-router-dom'
import { PageHeader } from '@/components/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent } from '@/components/ui/card'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useAuth } from '@/hooks/use-auth'
import { AccountTab } from '@/components/AccountTab'
import { AvailabilityTab } from '@/components/AvailabilityTab'
import { CareerTab } from '@/components/CareerTab'
import { PlayerProfilesTab } from '@/components/PlayerProfilesTab'

const TABS = ['account', 'career', 'players', 'availability'] as const
type Tab = (typeof TABS)[number]

export function ProfilePage() {
  const { user, refetchUser } = useAuth()
  const [params, setParams] = useSearchParams()
  const requested = params.get('tab')
  const tab: Tab = TABS.includes(requested as Tab) ? (requested as Tab) : 'account'

  useEffect(() => {
    refetchUser()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  function setTab(next: string) {
    setParams(next === 'account' ? {} : { tab: next }, { replace: true })
  }

  const overall = user?.performance_metrics?.overall
  const teamCount = user?.teams?.length ?? 0
  const tournamentCount = user?.tournaments?.length ?? 0

  return (
    <>
      <PageHeader title="My profile" description="Manage your account, sport profiles, teams, tournaments, and performance summary." />

      {overall && (
        <Card className="mb-5 bg-muted/40 shadow-none">
          <CardContent className="flex flex-wrap items-center justify-between gap-4 py-3.5 text-sm">
            <div className="flex flex-wrap items-center gap-4">
              <div>
                <span className="text-xs text-muted-foreground">Matches</span>
                <p className="font-semibold tabular-nums">{overall.matches_played}</p>
              </div>
              <div>
                <span className="text-xs text-muted-foreground">Wins</span>
                <p className="font-semibold tabular-nums">
                  {overall.wins} ({overall.win_rate}%)
                </p>
              </div>
              <div>
                <span className="text-xs text-muted-foreground">Goals / Pts</span>
                <p className="font-semibold tabular-nums">{overall.goals_or_points}</p>
              </div>
              <div>
                <span className="text-xs text-muted-foreground">ELO</span>
                <p className="font-semibold tabular-nums">{overall.elo_rating}</p>
              </div>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <Badge variant="outline">{teamCount} team{teamCount === 1 ? '' : 's'}</Badge>
              <Badge variant="outline">{tournamentCount} tournament{tournamentCount === 1 ? '' : 's'}</Badge>
            </div>
          </CardContent>
        </Card>
      )}

      <Tabs value={tab} onValueChange={setTab}>
        <TabsList className="h-auto w-full justify-start overflow-x-auto sm:w-auto">
          <TabsTrigger value="account">Account</TabsTrigger>
          <TabsTrigger value="career">Teams &amp; Stats</TabsTrigger>
          <TabsTrigger value="players">Player profiles</TabsTrigger>
          <TabsTrigger value="availability">Availability</TabsTrigger>
        </TabsList>
        <TabsContent value="account">
          <AccountTab />
        </TabsContent>
        <TabsContent value="career">
          <CareerTab />
        </TabsContent>
        <TabsContent value="players">
          <PlayerProfilesTab />
        </TabsContent>
        <TabsContent value="availability">
          <AvailabilityTab onGoToProfiles={() => setTab('players')} />
        </TabsContent>
      </Tabs>
    </>
  )
}
