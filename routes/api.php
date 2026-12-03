<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\LearnerController;
use App\Http\Controllers\Api\LearningModeController;
use App\Http\Controllers\Api\MethodController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RankingController;
use App\Http\Controllers\Api\SubjectController;
use App\Http\Controllers\Api\SubjectFolderController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The API — for our own apps
|--------------------------------------------------------------------------
|
| Served under /api/v1 (bootstrap/app.php). Every route here sits behind
| VerifyApiToken, prepended to the `api` group, so each request carries the
| app's `Dth-Token` before anything else is looked at — the routes below cannot
| forget it. Which learner is calling is the Sanctum bearer token's job.
|
| The rules are the web's: the same form requests, policies and services. The
| one thing the API cannot do is descend as a guest — a guest's subjects live
| in a browser session — so the descent is for signed-in learners here.
|
*/

Route::name('api.')->group(function () {

    /*
    | Public — the app's token, and no account.
    */

    Route::get('learning-modes', [LearningModeController::class, 'index'])->name('learning-modes.index');

    Route::prefix('methods')->as('methods.')->group(function () {
        Route::get('/', [MethodController::class, 'index'])->name('index');
        Route::get('{slug}', [MethodController::class, 'show'])->name('show');
    });

    // The token IS the capability: unsharing nulls it and the link dies.
    Route::get('shared/{token}', [SubjectController::class, 'shared'])->name('subjects.shared');

    /*
    | Signing in — credentials, or a Google ID token, for a device token.
    */

    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register')->name('register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
    Route::post('auth/google', [AuthController::class, 'google'])->middleware('throttle:oauth')->name('google');

    /*
    | A signed-in learner.
    */

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::post('email/verification-notification', [AuthController::class, 'resendVerification'])
            ->middleware('throttle:6,1')->name('verification.send');

        Route::prefix('profile')->as('profile.')->group(function () {
            Route::get('/', [ProfileController::class, 'show'])->name('show');
            Route::put('/', [ProfileController::class, 'update'])->name('update');
            Route::put('password', [ProfileController::class, 'updatePassword'])->name('password');
            // POST, not PUT: PHP parses multipart bodies on POST only.
            Route::post('avatar', [ProfileController::class, 'updateAvatar'])->name('avatar');
            Route::put('ranking', [ProfileController::class, 'updateRanking'])->name('ranking');
            Route::put('locale', [ProfileController::class, 'updateLocale'])->name('locale');
        });

        Route::get('rankings', [RankingController::class, 'index'])->name('rankings.index');
        Route::get('learners/{user}', [LearnerController::class, 'show'])->name('learners.show');

        Route::prefix('subjects')->as('subjects.')->group(function () {
            Route::get('/', [SubjectController::class, 'index'])->name('index');
            // Opening a subject costs money, and with a link it costs a fetch.
            Route::post('/', [ChatController::class, 'store'])->middleware('throttle:descend')->name('store');
            Route::delete('/', [SubjectController::class, 'destroy'])->name('destroy');

            Route::get('{conversation}', [ChatController::class, 'show'])->can('view', 'conversation')->name('show');

            Route::middleware('can:update,conversation')->group(function () {
                Route::get('{conversation}/stream', [ChatController::class, 'stream'])->name('stream');
                Route::post('{conversation}/checkpoint', [ChatController::class, 'checkpoint'])->name('checkpoint');
                Route::patch('{conversation}/approach', [ChatController::class, 'approach'])->name('approach');
                Route::put('{conversation}/share', [SubjectController::class, 'share'])->name('share');
                Route::delete('{conversation}/share', [SubjectController::class, 'unshare'])->name('unshare');
                Route::patch('{conversation}/folder', [SubjectController::class, 'file'])->name('file');
            });
        });

        Route::prefix('folders')->as('folders.')->group(function () {
            Route::get('/', [SubjectFolderController::class, 'index'])->name('index');
            Route::post('/', [SubjectFolderController::class, 'store'])->name('store');
            Route::patch('{folder}', [SubjectFolderController::class, 'update'])->can('update', 'folder')->name('update');
            Route::delete('{folder}', [SubjectFolderController::class, 'destroy'])->can('delete', 'folder')->name('destroy');
        });
    });
});
