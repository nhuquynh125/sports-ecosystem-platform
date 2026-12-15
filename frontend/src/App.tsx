import { lazy, Suspense } from 'react'
import { Route, Routes } from 'react-router-dom'
import { AppLayout } from '@/components/AppLayout'
import { Spinner } from '@/components/Spinner'
import { DashboardPage } from '@/pages/DashboardPage'
import { LoginPage } from '@/pages/LoginPage'
import { NotFoundPage } from '@/pages/NotFoundPage'
import { ProfilePage } from '@/pages/ProfilePage'
import { RegisterPage } from '@/pages/RegisterPage'
import { GuestRoute } from '@/routes/GuestRoute'
import { ProtectedRoute } from '@/routes/ProtectedRoute'
const SportIQPage = lazy(() => import('@/pages/SportIQPage').then((m) => ({ default: m.SportIQPage })))
const TrainingPlansPage = lazy(() =>
  import('@/pages/TrainingPlansPage').then((m) => ({ default: m.TrainingPlansPage })),
)

const EvaluatePage = lazy(() => import('@/pages/EvaluatePage').then((m) => ({ default: m.EvaluatePage })))
const ReportPage = lazy(() => import('@/pages/ReportPage').then((m) => ({ default: m.ReportPage })))
const ComparePage = lazy(() => import('@/pages/ComparePage').then((m) => ({ default: m.ComparePage })))
const CoachScoutingPage = lazy(() => import('@/pages/CoachScoutingPage').then((m) => ({ default: m.CoachScoutingPage })))

// Admin
const AdminUsersPage = lazy(() =>
  import('@/pages/AdminUsersPage').then((m) => ({ default: m.AdminUsersPage })),
)
const AdminAnalyticsPage = lazy(() =>
  import('@/pages/AdminAnalyticsPage').then((m) => ({ default: m.AdminAnalyticsPage })),
)

// CourtBook â€” venue browsing & booking
const VenuesPage = lazy(() =>
  import('@/pages/VenuesPage').then((m) => ({ default: m.VenuesPage })),
)
const VenueDetailPage = lazy(() =>
  import('@/pages/VenueDetailPage').then((m) => ({ default: m.VenueDetailPage })),
)
const MyBookingsPage = lazy(() =>
  import('@/pages/MyBookingsPage').then((m) => ({ default: m.MyBookingsPage })),
)
const OwnerVenuesPage = lazy(() =>
  import('@/pages/OwnerVenuesPage').then((m) => ({ default: m.OwnerVenuesPage })),
)

// SportArena â€” teams
const TeamsPage = lazy(() =>
  import('@/pages/TeamsPage').then((m) => ({ default: m.TeamsPage })),
)
const TeamDetailPage = lazy(() =>
  import('@/pages/TeamDetailPage').then((m) => ({ default: m.TeamDetailPage })),
)

// SportArena â€” tournaments
const TournamentsPage = lazy(() =>
  import('@/pages/TournamentsPage').then((m) => ({ default: m.TournamentsPage })),
)
const TournamentDetailPage = lazy(() =>
  import('@/pages/TournamentDetailPage').then((m) => ({
    default: m.TournamentDetailPage,
  })),
)

// Organizer dashboard
const OrganizerTournamentsPage = lazy(() =>
  import('@/pages/OrganizerTournamentsPage').then((m) => ({
    default: m.OrganizerTournamentsPage,
  })),
)
const TournamentManagePage = lazy(() =>
  import('@/pages/TournamentManagePage').then((m) => ({
    default: m.TournamentManagePage,
  })),
)

const SuspenseFallback = () => (
  <div className="flex justify-center py-20">
    <Spinner className="size-7" />
  </div>
)

const MatchesPage = lazy(() => import('@/pages/MatchesPage').then((m) => ({ default: m.MatchesPage })))
const CreateMatchPage = lazy(() => import('@/pages/CreateMatchPage').then((m) => ({ default: m.CreateMatchPage })))
const MatchDetailPage = lazy(() => import('@/pages/MatchDetailPage').then((m) => ({ default: m.MatchDetailPage })))
const MyMatchesPage = lazy(() => import('@/pages/MyMatchesPage').then((m) => ({ default: m.MyMatchesPage })))
const FootballManagerPage = lazy(() => import('@/pages/FootballManagerPage'))


export default function App() {
  return (
    <Routes>
      <Route element={<GuestRoute />}>
        <Route path="/login" element={<LoginPage />} />
        <Route path="/register" element={<RegisterPage />} />
      </Route>

      {/* Any signed-in user */}
      <Route element={<ProtectedRoute />}>
        <Route element={<AppLayout />}>
          <Route index element={<DashboardPage />} />
          <Route path="/profile" element={<ProfilePage />} />

          {/* CourtBook â€” venue browsing & booking */}
          <Route
            path="/venues"
            element={
              <Suspense fallback={<SuspenseFallback />}>
                <VenuesPage />
              </Suspense>
            }
          />
          <Route
            path="/venues/:id"
            element={
              <Suspense fallback={<SuspenseFallback />}>
                <VenueDetailPage />
              </Suspense>
            }
          />
          <Route
            path="/bookings/me"
            element={
              <Suspense fallback={<SuspenseFallback />}>
                <MyBookingsPage />
              </Suspense>
            }
          />

          {/* SportArena â€” Teams */}
          <Route
            path="/teams"
            element={
              <Suspense fallback={<SuspenseFallback />}>
                <TeamsPage />
              </Suspense>
            }
          />
          <Route
            path="/teams/:id"
            element={
              <Suspense fallback={<SuspenseFallback />}>
                <TeamDetailPage />
              </Suspense>
            }
          />

          {/* SportArena â€” Tournaments */}
          <Route
            path="/tournaments"
            element={
              <Suspense fallback={<SuspenseFallback />}>
                <TournamentsPage />
              </Suspense>
            }
          />
          <Route
            path="/tournaments/:id"
            element={
              <Suspense fallback={<SuspenseFallback />}>
                <TournamentDetailPage />
              </Suspense>
            }
          />

          {/* Venue owner dashboard */}
          <Route element={<ProtectedRoute roles={['venue_owner', 'admin']} />}>
            <Route
              path="/owner/venues"
              element={
                <Suspense fallback={<SuspenseFallback />}>
                  <OwnerVenuesPage />
                </Suspense>
              }
            />
          </Route>

          {/* Organizer dashboard */}
          <Route element={<ProtectedRoute roles={['organizer', 'admin']} />}>
            <Route
              path="/organizer/tournaments"
              element={
                <Suspense fallback={<SuspenseFallback />}>
                  <OrganizerTournamentsPage />
                </Suspense>
              }
            />
            <Route
              path="/organizer/tournaments/:id/manage"
              element={
                <Suspense fallback={<SuspenseFallback />}>
                  <TournamentManagePage />
                </Suspense>
              }
            />
          </Route>

          {/* Admin */}
          <Route element={<ProtectedRoute roles={['admin']} />}>
            <Route
              path="/admin/analytics"
              element={
                <Suspense fallback={<SuspenseFallback />}>
                  <AdminAnalyticsPage />
                </Suspense>
              }
            />
            <Route
              path="/admin/users"
              element={
                <Suspense fallback={<SuspenseFallback />}>
                  <AdminUsersPage />
                </Suspense>
              }
            />
          </Route>
          {/* SportScout AI (coach / admin) */}
<Route element={<ProtectedRoute roles={['coach', 'admin']} />}>
  <Route path="/scout/evaluate" element={<Suspense fallback={<SuspenseFallback />}><EvaluatePage /></Suspense>} />
  <Route path="/scout/report/:id" element={<Suspense fallback={<SuspenseFallback />}><ReportPage /></Suspense>} />
  <Route path="/scout/compare" element={<Suspense fallback={<SuspenseFallback />}><ComparePage /></Suspense>} />
  <Route path="/coach/scouting" element={<Suspense fallback={<SuspenseFallback />}><CoachScoutingPage /></Suspense>} />
</Route>
          <Route path="/matches" element={<Suspense fallback={<SuspenseFallback />}><MatchesPage /></Suspense>} />
          <Route path="/matches/create" element={<Suspense fallback={<SuspenseFallback />}><CreateMatchPage /></Suspense>} />
          <Route path="/matches/me" element={<Suspense fallback={<SuspenseFallback />}><MyMatchesPage /></Suspense>} />
          <Route path="/matches/:id" element={<Suspense fallback={<SuspenseFallback />}><MatchDetailPage /></Suspense>} />
          <Route path="/sportiq" element={<Suspense fallback={<SuspenseFallback />}><SportIQPage /></Suspense>} />
          <Route path="/sportiq/plans" element={<Suspense fallback={<SuspenseFallback />}><TrainingPlansPage /></Suspense>} />
          <Route path="/fm" element={<Suspense fallback={<SuspenseFallback />}><FootballManagerPage /></Suspense>} />
          <Route path="*" element={<NotFoundPage />} />
        </Route>
      </Route>
    </Routes>
  )
}
