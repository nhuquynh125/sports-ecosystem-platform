<?php

namespace App\Http\Controllers;

use App\Models\AthleteProfile;
use App\Models\Booking;
use App\Models\Club;
use App\Models\Goal;
use App\Models\MatchPlayer;
use App\Models\PickupMatch;
use App\Models\Role;
use App\Models\ScoutingReport;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\Tournament;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Models\Venue;
use App\Models\Workout;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminAnalyticsController extends Controller
{
    private const WEEKS = 8;

    private const ROLE_LABELS = [
        'player' => 'Player',
        'coach' => 'Coach',
        'organizer' => 'Organizer',
        'venue_owner' => 'Venue Owner',
        'admin' => 'Admin',
    ];

    public function index(): JsonResponse
    {
        $today = Carbon::today();
        $firstWeek = $today->copy()->startOfWeek()->subWeeks(self::WEEKS - 1);

        // Users by role
        $roleCounts = DB::table('roles')
            ->leftJoin('user_roles', 'roles.id', '=', 'user_roles.role_id')
            ->select('roles.name', DB::raw('COUNT(user_roles.user_id) as user_count'))
            ->groupBy('roles.id', 'roles.name')
            ->get()
            ->keyBy('name');

        $usersByRole = collect(array_keys(self::ROLE_LABELS))->map(fn (string $roleName) => [
            'role' => $roleName,
            'label' => self::ROLE_LABELS[$roleName],
            'count' => (int) ($roleCounts->get($roleName)?->user_count ?? 0),
        ])->values()->all();

        foreach (Role::all() as $role) {
            if (! isset(self::ROLE_LABELS[$role->name])) {
                $usersByRole[] = [
                    'role' => $role->name,
                    'label' => ucfirst(str_replace('_', ' ', $role->name)),
                    'count' => (int) ($roleCounts->get($role->name)?->user_count ?? 0),
                ];
            }
        }

        // Bookings per week (last 8 weeks)
        $recentBookings = Booking::where('booking_date', '>=', $firstWeek->toDateString())
            ->get(['booking_date', 'status', 'total_price', 'created_at']);

        $bookingsByWeek = $recentBookings->groupBy(function (Booking $b) {
            $d = $b->booking_date ? Carbon::parse($b->booking_date) : Carbon::parse($b->created_at);

            return $d->startOfWeek()->toDateString();
        });

        $bookingsPerWeek = collect(range(0, self::WEEKS - 1))->map(function (int $i) use ($firstWeek, $bookingsByWeek) {
            $start = $firstWeek->copy()->addWeeks($i);
            $key = $start->toDateString();
            $items = $bookingsByWeek->get($key, collect());
            $confirmed = $items->whereIn('status', ['confirmed', 'completed']);

            return [
                'week_start' => $key,
                'label' => $start->format('m/d'),
                'count' => $items->count(),
                'confirmed' => $confirmed->count(),
                'revenue' => round((float) $confirmed->sum('total_price'), 2),
            ];
        })->values()->all();

        // Matches per week (last 8 weeks)
        $recentMatches = PickupMatch::where('created_at', '>=', $firstWeek->copy()->startOfDay())
            ->get(['created_at', 'match_date']);

        $matchesByWeek = $recentMatches->groupBy(function (PickupMatch $m) {
            $d = $m->created_at ? Carbon::parse($m->created_at) : Carbon::parse($m->match_date);

            return $d->startOfWeek()->toDateString();
        });

        $matchesPerWeek = collect(range(0, self::WEEKS - 1))->map(function (int $i) use ($firstWeek, $matchesByWeek) {
            $start = $firstWeek->copy()->addWeeks($i);
            $key = $start->toDateString();
            $items = $matchesByWeek->get($key, collect());

            return [
                'week_start' => $key,
                'label' => $start->format('m/d'),
                'count' => $items->count(),
            ];
        })->values()->all();

        // Matches & Tournaments by status
        $matchesByStatus = PickupMatch::select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->get()
            ->map(fn ($r) => ['status' => $r->status, 'count' => (int) $r->count])
            ->values()
            ->all();

        $tournamentsByStatus = Tournament::select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->get()
            ->map(fn ($r) => [
                'status' => $r->status === 'open' ? 'registration' : $r->status,
                'count' => (int) $r->count,
            ])
            ->values()
            ->all();

        // Summary KPIs
        $totalUsers = User::count();
        $activeUsers = User::where('is_active', true)->count();
        $totalBookings = Booking::count();
        $confirmedBookings = Booking::whereIn('status', ['confirmed', 'completed'])->count();
        $totalRevenue = (float) Booking::whereIn('status', ['confirmed', 'completed'])->sum('total_price');
        $matchesCreated = PickupMatch::count();
        $completedMatches = PickupMatch::where('status', 'completed')->count();
        $activeTournaments = Tournament::whereIn('status', ['open', 'registration_closed', 'ongoing'])->count();
        $totalTournaments = Tournament::count();
        $totalTeams = Team::where('is_active', true)->count();
        $totalWorkouts = Workout::count();
        $totalTrainingPlans = TrainingPlan::count();
        $totalScoutingReports = ScoutingReport::count();
        $totalClubs = Club::count();

        // Module adoption counts
        $courtbookUsers = Booking::distinct('user_id')->pluck('user_id')
            ->merge(Venue::distinct('owner_id')->pluck('owner_id'))
            ->unique()->count();

        $sportarenaUsers = TeamMember::distinct('user_id')->pluck('user_id')
            ->merge(Tournament::distinct('organizer_id')->pluck('organizer_id'))
            ->unique()->count();

        $sporthubUsers = MatchPlayer::where('status', 'joined')->distinct('user_id')->pluck('user_id')
            ->merge(PickupMatch::distinct('host_id')->pluck('host_id'))
            ->unique()->count();

        $sportiqUsers = Workout::distinct('user_id')->pluck('user_id')
            ->merge(Goal::distinct('user_id')->pluck('user_id'))
            ->merge(TrainingPlan::distinct('user_id')->pluck('user_id'))
            ->unique()->count();

        $sportscoutUsers = AthleteProfile::distinct('user_id')->count('user_id');
        $fmUsers = Club::distinct('owner_id')->count('owner_id');

        $moduleAdoption = [
            [
                'key' => 'courtbook',
                'module' => 'CourtBook',
                'description' => 'Venues & court bookings',
                'active_users' => $courtbookUsers,
                'records' => $totalBookings + Venue::count(),
            ],
            [
                'key' => 'sportarena',
                'module' => 'SportArena',
                'description' => 'Teams & tournaments',
                'active_users' => $sportarenaUsers,
                'records' => $totalTeams + $totalTournaments,
            ],
            [
                'key' => 'sporthub',
                'module' => 'SportHub',
                'description' => 'Pickup matches & chat',
                'active_users' => $sporthubUsers,
                'records' => $matchesCreated,
            ],
            [
                'key' => 'sportiq',
                'module' => 'SportIQ',
                'description' => 'Workouts, goals & AI plans',
                'active_users' => $sportiqUsers,
                'records' => $totalWorkouts + Goal::count() + $totalTrainingPlans,
            ],
            [
                'key' => 'sportscout',
                'module' => 'SportScout',
                'description' => 'Talent evaluation & watchlists',
                'active_users' => $sportscoutUsers,
                'records' => $totalScoutingReports,
            ],
            [
                'key' => 'fm',
                'module' => 'Football Manager',
                'description' => 'Clubs, tactics & simulations',
                'active_users' => $fmUsers,
                'records' => $totalClubs,
            ],
        ];

        return response()->json([
            'summary' => [
                'total_users' => $totalUsers,
                'active_users' => $activeUsers,
                'total_bookings' => $totalBookings,
                'confirmed_bookings' => $confirmedBookings,
                'total_booking_revenue' => round($totalRevenue, 2),
                'matches_created' => $matchesCreated,
                'completed_matches' => $completedMatches,
                'active_tournaments' => $activeTournaments,
                'total_tournaments' => $totalTournaments,
                'total_teams' => $totalTeams,
                'total_workouts' => $totalWorkouts,
                'total_training_plans' => $totalTrainingPlans,
                'total_scouting_reports' => $totalScoutingReports,
                'total_clubs' => $totalClubs,
            ],
            'users_by_role' => $usersByRole,
            'bookings_per_week' => $bookingsPerWeek,
            'matches_per_week' => $matchesPerWeek,
            'matches_by_status' => $matchesByStatus,
            'tournaments_by_status' => $tournamentsByStatus,
            'module_adoption' => $moduleAdoption,
        ]);
    }
}
