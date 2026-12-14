<?php

use App\Http\Controllers\Scout\ScoutController;
use App\Http\Controllers\Scout\WatchlistController;
use Illuminate\Support\Facades\Route;

/*
 | SportScout AI. Required from routes/api.php INSIDE the `auth.jwt` group, so every route here
 | is already authenticated and served under /api/v1.
 */
Route::prefix('scout')->group(function () {
    Route::post('/profiles', [ScoutController::class, 'storeProfile']);
    Route::get('/profiles/{user_id}', [ScoutController::class, 'showProfile'])->whereNumber('user_id');
    Route::post('/evaluate', [ScoutController::class, 'evaluate']);

    // Talent pool, comparison and watchlist: coaches (and admins) only.
    Route::middleware('role:coach,admin')->group(function () {
        Route::get('/athletes', [ScoutController::class, 'athletes']);
        Route::get('/compare', [ScoutController::class, 'compare']);

        Route::get('/watchlist', [WatchlistController::class, 'index']);
        Route::post('/watchlist', [WatchlistController::class, 'store']);
        Route::delete('/watchlist/{athlete_profile_id}', [WatchlistController::class, 'destroy'])->whereNumber('athlete_profile_id');
    });
});
