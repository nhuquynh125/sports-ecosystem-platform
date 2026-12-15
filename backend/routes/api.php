<?php

use App\Http\Controllers\AdminAnalyticsController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\CourtController;
use App\Http\Controllers\FootballManagerController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PickupMatchController;
use App\Http\Controllers\PlayerProfileController;
use App\Http\Controllers\ScoutController;
use App\Http\Controllers\SmartMatchController;
use App\Http\Controllers\SportController;
use App\Http\Controllers\SportIQController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TournamentController;
use App\Http\Controllers\TrainingPlanController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VenueController;
use App\Http\Controllers\WatchlistController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes
|--------------------------------------------------------------------------
| Prefix /api/v1 được thêm tự động trong bootstrap/app.php (apiPrefix: 'api/v1'),
| nên ở đây KHÔNG viết lại prefix.
|
| Quy tắc thứ tự: route cố định (/me, /mine, /read-all...) luôn đặt TRƯỚC route
| có tham số ({id}) để không bị bắt nhầm.
*/

// ───────────────────────────── Health check ─────────────────────────────
Route::get('/health', fn () => response()->json([
    'status' => 'ok',
    'service' => 'sports-ecosystem-api',
    'version' => '1.0.0',
]));

// ───────────────────────────── Auth (public + token) ─────────────────────────────
Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);

    Route::middleware('auth.jwt')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/refresh', [AuthController::class, 'refresh']);
    });
});

// ───────────────────────────── Protected (cần JWT) ─────────────────────────────
Route::middleware('auth.jwt')->group(function () {

    // ── Users ──
    Route::get('/users/me', [AuthController::class, 'me']);
    Route::patch('/users/me', [UserController::class, 'updateMe']);
    Route::post('/users/me/password', [UserController::class, 'changePassword']);
    Route::patch('/users/me/password', [UserController::class, 'changePassword']); // legacy
    Route::delete('/users/me', [UserController::class, 'destroyMe']);
    Route::get('/users', [UserController::class, 'index'])->middleware('role:admin');
    Route::get('/users/{id}', [UserController::class, 'show'])->whereNumber('id');

    // ── Admin ──
    Route::prefix('admin')->middleware('role:admin')->group(function () {
        Route::get('/analytics', [AdminAnalyticsController::class, 'index']);
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::patch('/users/{id}/status', [AdminUserController::class, 'updateStatus'])->whereNumber('id');
        Route::put('/users/{id}/roles', [AdminUserController::class, 'updateRoles'])->whereNumber('id');
        Route::patch('/users/{id}/roles', [AdminUserController::class, 'updateRoles'])->whereNumber('id'); // legacy
    });

    // ── Sports ──
    Route::get('/sports', [SportController::class, 'index']);
    Route::get('/sports/{id}', [SportController::class, 'show'])->whereNumber('id');
    Route::middleware('role:admin')->group(function () {
        Route::post('/sports', [SportController::class, 'store']);
        Route::put('/sports/{id}', [SportController::class, 'update'])->whereNumber('id');
        Route::delete('/sports/{id}', [SportController::class, 'destroy'])->whereNumber('id');
    });

    // ── Player profiles ──
    Route::prefix('player-profiles')->group(function () {
        Route::get('/me', [PlayerProfileController::class, 'mine']);
        Route::post('/', [PlayerProfileController::class, 'store']);
        Route::patch('/{id}', [PlayerProfileController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}', [PlayerProfileController::class, 'destroy'])->whereNumber('id');
        Route::get('/{id}/availability', [PlayerProfileController::class, 'slots'])->whereNumber('id');
        Route::post('/{id}/availability', [PlayerProfileController::class, 'addSlot'])->whereNumber('id');
        Route::patch('/{id}/availability/{slotId}', [PlayerProfileController::class, 'updateSlot'])->whereNumber(['id', 'slotId']);
        Route::delete('/{id}/availability/{slotId}', [PlayerProfileController::class, 'deleteSlot'])->whereNumber(['id', 'slotId']);
    });

    // Legacy: một profile / user
    Route::get('/players/profile', [PlayerProfileController::class, 'myProfile']);
    Route::post('/players/profile', [PlayerProfileController::class, 'store']);
    Route::put('/players/profile', [PlayerProfileController::class, 'update']);
    Route::get('/players/profile/availability', [PlayerProfileController::class, 'availability']);
    Route::post('/players/profile/availability', [PlayerProfileController::class, 'addAvailability']);
    Route::delete('/players/profile/availability/{id}', [PlayerProfileController::class, 'removeAvailability'])->whereNumber('id');
    Route::get('/players/{userId}/profile', [PlayerProfileController::class, 'show'])->whereNumber('userId');

    // ── Notifications ──
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead'])->whereNumber('id');

    // ── Chat ──
    Route::get('/chat/rooms', [ChatController::class, 'rooms']);
    Route::post('/chat/rooms', [ChatController::class, 'createRoom']);
    Route::get('/chat/rooms/{roomId}/messages', [ChatController::class, 'messages'])->whereNumber('roomId');
    Route::post('/chat/rooms/{roomId}/messages', [ChatController::class, 'sendMessage'])->whereNumber('roomId');

    // ── Venues & Courts (CourtBook) ──
    Route::get('/venues', [VenueController::class, 'index']);
    Route::get('/venues/owner/mine', [VenueController::class, 'mine'])->middleware('role:venue_owner,admin');
    Route::post('/venues', [VenueController::class, 'store'])->middleware('role:venue_owner,admin');
    Route::get('/venues/{id}', [VenueController::class, 'show'])->whereNumber('id');
    Route::get('/venues/{id}/availability', [VenueController::class, 'availability'])->whereNumber('id');
    Route::get('/venues/{id}/courts', [CourtController::class, 'byVenue'])->whereNumber('id');

    Route::middleware('role:venue_owner,admin')->group(function () {
        Route::put('/venues/{id}', [VenueController::class, 'update'])->whereNumber('id');
        Route::patch('/venues/{id}', [VenueController::class, 'update'])->whereNumber('id');
        Route::delete('/venues/{id}', [VenueController::class, 'destroy'])->whereNumber('id');
        Route::post('/venues/{id}/courts', [CourtController::class, 'store'])->whereNumber('id');
        Route::patch('/venues/{id}/courts/{courtId}', [CourtController::class, 'update'])->whereNumber(['id', 'courtId']);
    });

    // ── Bookings ──
    Route::get('/bookings', [BookingController::class, 'index']);
    Route::post('/bookings', [BookingController::class, 'store']);
    Route::get('/bookings/me', [BookingController::class, 'mine']);
    Route::get('/bookings/venue/{venueId}', [BookingController::class, 'venueBookings'])
        ->whereNumber('venueId')
        ->middleware('role:venue_owner,admin');
    Route::get('/bookings/{id}', [BookingController::class, 'show'])->whereNumber('id');
    Route::delete('/bookings/{id}', [BookingController::class, 'destroy'])->whereNumber('id');

    // ── Teams ──
    Route::get('/teams', [TeamController::class, 'index']);
    Route::post('/teams', [TeamController::class, 'store']);
    Route::get('/teams/me', [TeamController::class, 'mine']);
    Route::get('/teams/{id}', [TeamController::class, 'show'])->whereNumber('id');
    Route::put('/teams/{id}', [TeamController::class, 'update'])->whereNumber('id');
    Route::delete('/teams/{id}', [TeamController::class, 'destroy'])->whereNumber('id');
    Route::post('/teams/{id}/members', [TeamController::class, 'addMember'])->whereNumber('id');
    Route::delete('/teams/{id}/members/{userId}', [TeamController::class, 'removeMember'])->whereNumber(['id', 'userId']);

    // ── Tournaments (SportArena) ──
    Route::get('/tournaments', [TournamentController::class, 'index']);
    Route::get('/tournaments/{id}', [TournamentController::class, 'show'])->whereNumber('id');
    Route::post('/tournaments/{id}/register', [TournamentController::class, 'registerTeam'])->whereNumber('id');
    Route::get('/tournaments/{id}/matches', [TournamentController::class, 'matches'])->whereNumber('id');
    Route::get('/tournaments/{id}/standings', [TournamentController::class, 'standings'])->whereNumber('id');
    Route::get('/tournaments/{id}/top-scorers', [TournamentController::class, 'topScorers'])->whereNumber('id');

    Route::middleware('role:organizer,admin')->group(function () {
        Route::post('/tournaments', [TournamentController::class, 'store']);
        Route::put('/tournaments/{id}', [TournamentController::class, 'update'])->whereNumber('id');
        Route::delete('/tournaments/{id}', [TournamentController::class, 'destroy'])->whereNumber('id');
        Route::patch('/tournaments/{id}/registrations/{teamId}', [TournamentController::class, 'decideRegistration'])->whereNumber(['id', 'teamId']); // frontend dùng
        Route::patch('/tournaments/{id}/teams/{teamId}/approve', [TournamentController::class, 'approveTeam'])->whereNumber(['id', 'teamId']);
        Route::patch('/tournaments/{id}/teams/{teamId}/reject', [TournamentController::class, 'rejectTeam'])->whereNumber(['id', 'teamId']);
        Route::post('/tournaments/{id}/groups', [TournamentController::class, 'assignGroups'])->whereNumber('id');
        Route::post('/tournaments/{id}/generate-schedule', [TournamentController::class, 'generateSchedule'])->whereNumber('id');
        Route::patch('/tournaments/{id}/matches/{matchId}/result', [TournamentController::class, 'updateMatchResult'])->whereNumber(['id', 'matchId']);
    });

    // ── Pickup matches (SportHub) ──
    Route::get('/matches', [PickupMatchController::class, 'index']);
    Route::post('/matches', [PickupMatchController::class, 'store']);
    Route::get('/matches/{id}', [PickupMatchController::class, 'show'])->whereNumber('id');
    Route::put('/matches/{id}', [PickupMatchController::class, 'update'])->whereNumber('id');
    Route::delete('/matches/{id}', [PickupMatchController::class, 'destroy'])->whereNumber('id');
    Route::post('/matches/{id}/join', [PickupMatchController::class, 'join'])->whereNumber('id');
    Route::delete('/matches/{id}/leave', [PickupMatchController::class, 'leave'])->whereNumber('id');
    Route::post('/matches/{id}/ratings', [PickupMatchController::class, 'rate'])->whereNumber('id');

    // ── AI Smart Match ──
    Route::post('/ai/smart-match', [SmartMatchController::class, 'recommend']);
    Route::get('/ai/smart-match/evaluate', [SmartMatchController::class, 'evaluate']);

    // ── SportIQ ──
    // {id} không ràng buộc whereNumber: controller tự kiểm tra bằng ctype_digit() và trả 404 dạng JSON.
    Route::prefix('sportiq')->group(function () {
        Route::get('/summary', [SportIQController::class, 'summary']);
        Route::get('/workouts', [SportIQController::class, 'workouts']);
        Route::post('/workouts', [SportIQController::class, 'storeWorkout']);
        Route::delete('/workouts/{id}', [SportIQController::class, 'destroyWorkout']);
        Route::get('/goals', [SportIQController::class, 'goals']);
        Route::post('/goals', [SportIQController::class, 'storeGoal']);
        Route::patch('/goals/{id}', [SportIQController::class, 'updateGoal']);
        Route::delete('/goals/{id}', [SportIQController::class, 'destroyGoal']);

        Route::get('/training-plans', [TrainingPlanController::class, 'index']);
        Route::post('/training-plans/generate', [TrainingPlanController::class, 'generate']);
        Route::patch('/training-plan-details/{id}/toggle', [TrainingPlanController::class, 'toggleDetail']);
    });

    // ── SportScout AI ──
    Route::prefix('scout')->group(function () {
        Route::post('/profiles', [ScoutController::class, 'storeProfile']);
        Route::get('/profiles/{user_id}', [ScoutController::class, 'showProfile'])->whereNumber('user_id');
        Route::post('/evaluate', [ScoutController::class, 'evaluate']);

        // Kho tài năng, so sánh, watchlist: chỉ coach và admin
        Route::middleware('role:coach,admin')->group(function () {
            Route::get('/athletes', [ScoutController::class, 'athletes']);
            Route::get('/compare', [ScoutController::class, 'compare']);

            Route::get('/watchlist', [WatchlistController::class, 'index']);
            Route::post('/watchlist', [WatchlistController::class, 'store']);
            Route::delete('/watchlist/{athlete_profile_id}', [WatchlistController::class, 'destroy'])->whereNumber('athlete_profile_id');
        });
    });

    // ── Football Manager Lite ──
    Route::prefix('fm')->group(function () {
        Route::get('clubs', [FootballManagerController::class, 'clubs']);
        Route::post('clubs', [FootballManagerController::class, 'storeClub']);
        Route::get('clubs/{club}', [FootballManagerController::class, 'showClub'])->whereNumber('club');

        Route::post('clubs/{club}/players', [FootballManagerController::class, 'storePlayer'])->whereNumber('club');
        Route::patch('players/{player}', [FootballManagerController::class, 'updatePlayer'])->whereNumber('player');
        Route::delete('players/{player}', [FootballManagerController::class, 'destroyPlayer'])->whereNumber('player');

        Route::get('importable-teams', [FootballManagerController::class, 'importableTeams']);
        Route::post('clubs/{club}/import-team/{teamId}', [FootballManagerController::class, 'importTeam'])
            ->whereNumber(['club', 'teamId']);

        Route::get('clubs/{club}/lineups', [FootballManagerController::class, 'lineups'])->whereNumber('club');
        Route::post('clubs/{club}/lineups', [FootballManagerController::class, 'storeLineup'])->whereNumber('club');

        Route::post('clubs/{club}/analyze', [FootballManagerController::class, 'analyze'])->whereNumber('club');
        Route::post('clubs/{club}/ask', [FootballManagerController::class, 'ask'])->whereNumber('club');
        Route::post('simulate', [FootballManagerController::class, 'simulate']);
    });
});
