<?php

use App\Http\Controllers\Embed\SiteReviewEmbedController;
use App\Http\Middleware\AuthenticateSiteReview;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

// The site review embed's API (/review-api/…), called cross-origin from
// clients' dev sites -- see AuthenticateSiteReview. Loaded on its own in
// bootstrap/app.php: no session, cookies or CSRF, and outside /api so the
// app's own CORS config never answers for it.
Route::middleware([AuthenticateSiteReview::class, 'throttle:120,1', SubstituteBindings::class])->group(function () {
    // Preflights, answered by the middleware.
    Route::options('{any}', fn () => response()->noContent())->where('any', '.*');

    Route::get('review', [SiteReviewEmbedController::class, 'show']);
    Route::get('comments', [SiteReviewEmbedController::class, 'index']);
    Route::post('comments', [SiteReviewEmbedController::class, 'store'])->middleware('throttle:30,1');
    Route::post('comments/{comment}/replies', [SiteReviewEmbedController::class, 'reply'])->middleware('throttle:30,1');
    Route::patch('comments/{comment}', [SiteReviewEmbedController::class, 'update']);
});
