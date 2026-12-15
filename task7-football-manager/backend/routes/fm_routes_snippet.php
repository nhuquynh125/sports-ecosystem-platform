<?php
// Paste INSIDE the existing authenticated /api/v1 group in routes/api.php
// (the same group that holds the /sportiq routes). Add at the top of the file:
//   use App\Http\Controllers\Api\V1\FootballManagerController;

Route::prefix('fm')->group(function () {
    Route::get('clubs', [FootballManagerController::class, 'clubs']);
    Route::post('clubs', [FootballManagerController::class, 'storeClub']);
    Route::get('clubs/{club}', [FootballManagerController::class, 'showClub']);

    Route::post('clubs/{club}/players', [FootballManagerController::class, 'storePlayer']);
    Route::patch('players/{player}', [FootballManagerController::class, 'updatePlayer']);
    Route::delete('players/{player}', [FootballManagerController::class, 'destroyPlayer']);

    Route::get('importable-teams', [FootballManagerController::class, 'importableTeams']);
    Route::post('clubs/{club}/import-team/{teamId}', [FootballManagerController::class, 'importTeam'])
        ->whereNumber('teamId');

    Route::get('clubs/{club}/lineups', [FootballManagerController::class, 'lineups']);
    Route::post('clubs/{club}/lineups', [FootballManagerController::class, 'storeLineup']);
});
