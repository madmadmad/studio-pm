<?php

use App\Exceptions\LedgerException;
use App\Http\Controllers\Embed\EmbedScriptController;
use App\Http\Middleware\EnsureContactHasPortalAccess;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserIsStaff;
use App\Http\Middleware\FullPageOAuthRedirect;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NoIndex;
use App\Http\Middleware\PortalPreviewReadOnly;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\RestrictAccountant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The site review embed's API: cross-origin, token only, no session
        // (routes/embed.php).
        // The embed script itself is served by the app too, never cached
        // without checking (EmbedScriptController).
        then: function () {
            Route::prefix('review-api')->name('review-api.')->group(base_path('routes/embed.php'));
            Route::get('embed/review.js', EmbedScriptController::class)->name('embed.review');
        },
    )
    // Chat's private and presence channels (routes/channels.php) are staff
    // only: /broadcasting/auth signs channels for an active staff User on the
    // web guard, never a Client Hub contact (whose session lives on the
    // `client` guard, sometimes alongside a staff one in a portal preview).
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth:web', 'staff']])
    ->withSchedule(function (Schedule $schedule): void {
        // Repeating invoices' copies first, so their 9 AM sends are queued.
        $schedule->command('invoices:create-repeats')->dailyAt('06:00')->timezone('America/New_York');
        $schedule->command('invoices:dispatch-scheduled-sends')->everyFiveMinutes();
        $schedule->command('invoices:send-reminders')->dailyAt('09:00')->timezone('America/New_York');
        // Bank charges into expenses every three hours (5am, 8am, 11am…), so
        // one posted during the day shows up that day, not the next morning.
        $schedule->command('plaid:sync')->cron('0 2-23/3 * * *')->timezone('America/New_York');
        // A new Linode charge split across clients by its invoice.
        $schedule->command('hosting:split-linode')->dailyAt('05:30')->timezone('America/New_York');
        // Check the sales tax rate each new year (CPA review).
        $schedule->command('sales-tax:remind')->yearlyOn(1, 2, '09:00')->timezone('America/New_York');
        // Checking and the card reconciled monthly (CPA review).
        $schedule->command('reconcile:remind')->monthlyOn(5, '09:00')->timezone('America/New_York');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // A mail app's own unsubscribe button posts with no CSRF token
        // (the link is signed instead).
        $middleware->validateCsrfTokens(except: ['updates/unsubscribe/*']);
        $middleware->web(append: [
            HandleInertiaRequests::class,
            FullPageOAuthRedirect::class,
        ]);
        $middleware->alias(['permission' => EnsureUserHasPermission::class, 'portal.preview' => PortalPreviewReadOnly::class, 'portal.access' => EnsureContactHasPortalAccess::class, 'staff' => EnsureUserIsStaff::class, 'accountant.restrict' => RestrictAccountant::class, 'two-factor.required' => RequireTwoFactor::class]);
        // Global, not just the web group -- a deactivated user's existing
        // session cookie could otherwise still hit the API guard directly.
        $middleware->append(EnsureUserIsActive::class);
        // No page is for search engines (and public/robots.txt).
        $middleware->append(NoIndex::class);

        // Laravel's default guest-redirect always points at route('login'),
        // regardless of which guard failed -- override so an unauthenticated
        // Client Hub request lands on the portal's own sign-in page instead
        // of the staff login screen.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('portal*') ? route('portal.login') : route('login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A ledger rule (a locked period, a posted entry) refused the
        // change: say so, like a validation error.
        $exceptions->render(fn (LedgerException $e, Request $request) => $request->is('api/*') || $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], 422)
            : null);
    })->create();
