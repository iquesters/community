<?php

/*
|--------------------------------------------------------------------------
| Community API v1  →  /api/community/v1/...
|--------------------------------------------------------------------------
| Loaded by foundation's ModuleApi (declared in composer.json extra.platform.api),
| which adds the /api/community/v1 prefix, the api middleware, the rate limit
| and the "api.community.v1." name prefix.
*/

use Illuminate\Support\Facades\Route;
use Iquesters\Community\Http\Controllers\Api\DirectoryApiController;
use Iquesters\Community\Http\Controllers\Api\MemberImportApiController;
use Iquesters\Community\Http\Controllers\Api\MembershipApiController;
use Iquesters\Foundation\Support\Uid;

// Super-admins and organisation admins, limited to their organisations.
Route::middleware(['auth:sanctum', 'ensure.community.manager'])->group(function () {
    Route::get('directory/fields', [MemberImportApiController::class, 'fields'])->name('directory.fields');
    Route::get('organisations', [MemberImportApiController::class, 'organisations'])->name('organisations');

    Route::prefix('member-records/import')->name('member-records.import.')->group(function () {
        Route::post('preview', [MemberImportApiController::class, 'preview'])->name('preview');
        Route::post('{token}', [MemberImportApiController::class, 'import'])
            ->where('token', Uid::PATTERN)
            ->name('store');
    });
});

// Joining an organisation from an app (its public page's Join as member): where they stand, the form, apply.
Route::middleware('auth:sanctum')->prefix('me')->name('me.')->group(function () {
    Route::get('memberships', [MembershipApiController::class, 'index'])->name('memberships');
    Route::get('membership/{uid}', [MembershipApiController::class, 'show'])->where('uid', Uid::PATTERN)->name('membership.show');
    Route::post('membership/{uid}', [MembershipApiController::class, 'apply'])->where('uid', Uid::PATTERN)->middleware('throttle:10,1')->name('membership.apply');
    // The organisation's directory, for its approved members.
    Route::get('directory/{uid}', DirectoryApiController::class)->where('uid', Uid::PATTERN)->name('directory');
});
