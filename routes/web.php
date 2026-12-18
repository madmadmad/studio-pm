<?php

use App\Http\Controllers\AvatarController;
use App\Http\Controllers\Chat\ChatAttachmentController;
use App\Http\Controllers\Dev\NotificationPreviewController;
use App\Http\Controllers\GoogleCalendarController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\Portal\TaskFileController as PortalTaskFileController;
use App\Http\Controllers\ProjectFileController;
use App\Http\Controllers\ProposalController;
use App\Http\Controllers\StudioContractController;
use App\Http\Controllers\TaskFileController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\Web\AcceptInvitationController;
use App\Http\Controllers\Web\AccountantSignInController;
use App\Http\Controllers\Web\AlertPageController;
use App\Http\Controllers\Web\BookkeepingPageController;
use App\Http\Controllers\Web\ChatPageController;
use App\Http\Controllers\Web\ClientPageController;
use App\Http\Controllers\Web\ClientUpdatePageController;
use App\Http\Controllers\Web\ClientUpdateUnsubscribeController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\ExpensePageController;
use App\Http\Controllers\Web\InvoicePageController;
use App\Http\Controllers\Web\LedgerPageController;
use App\Http\Controllers\Web\LedgerReportPageController;
use App\Http\Controllers\Web\MyWorkPageController;
use App\Http\Controllers\Web\PortalAuthController;
use App\Http\Controllers\Web\PortalPageController;
use App\Http\Controllers\Web\PortalPreviewController;
use App\Http\Controllers\Web\PortalProfilePageController;
use App\Http\Controllers\Web\ProfilePageController;
use App\Http\Controllers\Web\ProjectPageController;
use App\Http\Controllers\Web\ProposalPageController;
use App\Http\Controllers\Web\PublicInvoiceController;
use App\Http\Controllers\Web\PublicProposalController;
use App\Http\Controllers\Web\ReconciliationPageController;
use App\Http\Controllers\Web\SecurityPageController;
use App\Http\Controllers\Web\ServicePageController;
use App\Http\Controllers\Web\SettingsPageController;
use App\Http\Controllers\Web\TimePageController;
use App\Http\Controllers\Web\UserPageController;
use App\Http\Controllers\Web\VendorPageController;
use App\Http\Controllers\Web\WebManifestController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Avatars carry no sensitive business data, so unlike every other private
// upload in this app they're reachable by any authenticated actor of
// either guard rather than being scoped to a specific project -- see
// AvatarController's own docblock. Outside both the "auth"/"auth:client"
// groups below since either guard should work here.
Route::get('/avatars/users/{user}', [AvatarController::class, 'user'])->name('avatars.user');
Route::get('/avatars/contacts/{contact}', [AvatarController::class, 'contact'])->name('avatars.contact');
Route::get('/bio-photos/users/{user}', [AvatarController::class, 'userBioPhoto'])->name('bio-photos.user');

// Login, logout, and password reset are all registered by Fortify (see
// FortifyServiceProvider) -- it owns /login, /logout, /forgot-password, and
// /reset-password/{token}, pointed at our own Inertia pages via loginView()
// etc. rather than its default Blade views.

Route::middleware('guest')->group(function () {
    // The accountant's emailed sign-in link: asked for on the sign-in page.
    Route::post('/login/link', [AccountantSignInController::class, 'request'])->middleware('throttle:magic-link')->name('login.link');
    Route::get('/invite/{token}', [AcceptInvitationController::class, 'show'])->name('invite.show');
    Route::post('/invite/{token}', [AcceptInvitationController::class, 'store'])->name('invite.store');
});

// Signed, not guest-gated -- a link may be opened while an older session
// is still around; the signature and its one-time token are the real gate.
// Opening it only shows a Sign in button (mail scanners open links too);
// pressing it -- a POST to the same signed URL -- signs in.
Route::get('/login/link/{user}/{token}', [AccountantSignInController::class, 'confirm'])->middleware('signed')->name('login.link.verify');
Route::post('/login/link/{user}/{token}', [AccountantSignInController::class, 'verify'])->middleware('signed')->name('login.link.submit');

Route::get('/p/{token}', [PublicProposalController::class, 'show'])->name('proposals.public');
Route::get('/p/{token}/pdf', [PublicProposalController::class, 'pdf'])->name('proposals.public.pdf');
Route::get('/p/{token}/contract', [PublicProposalController::class, 'contract'])->name('proposals.public.contract');
// A team section photo, only for someone in that proposal's team.
Route::get('/p/{token}/team/{user}/photo', [PublicProposalController::class, 'teamPhoto'])->name('proposals.public.team-photo');
Route::get('/i/{token}', [PublicInvoiceController::class, 'show'])->name('invoices.public');
// The public pages report that they've been opened (App\Support\DocumentViews).
Route::post('/i/{token}/viewed', [PublicInvoiceController::class, 'viewed'])->middleware('throttle:30,1')->name('invoices.public.viewed');
Route::post('/p/{token}/viewed', [PublicProposalController::class, 'viewed'])->middleware('throttle:30,1')->name('proposals.public.viewed');
// A client update's unsubscribe link (signed, never expires).
Route::get('/updates/unsubscribe/{contact}', [ClientUpdateUnsubscribeController::class, 'show'])->middleware('signed')->name('client-updates.unsubscribe');
Route::post('/updates/unsubscribe/{contact}', [ClientUpdateUnsubscribeController::class, 'store'])->middleware(['signed', 'throttle:30,1']);
Route::get('/i/{token}/pdf', [PublicInvoiceController::class, 'pdf'])->name('invoices.public.pdf');

// The installable app's manifest (Add to Dock / Install / Home Screen).
Route::get('/manifest.webmanifest', WebManifestController::class)->name('manifest');

// The staff app. The accountant reaches only the corner of it that's
// theirs (RestrictAccountant).
Route::middleware(['auth', 'accountant.restrict', 'two-factor.required'])->group(function () {
    // Home (and where signing in lands) is the person's own work
    // (MyWorkPageController). It was /my-work until Nov 2026; that still
    // redirects, query and all, for bookmarks and installed apps. The
    // Overview is off the sidebar for now but still at /overview.
    Route::redirect('/', '/home')->name('home');
    Route::get('/home', [MyWorkPageController::class, 'index'])->name('my-work.index');
    Route::get('/my-work', fn (Request $request) => redirect('/home'.($request->getQueryString() ? '?'.$request->getQueryString() : '')));
    Route::get('/overview', [DashboardController::class, 'index'])->name('dashboard');

    // Connecting your own Google Calendar (Profile): out to Google's
    // sign-in and back. Staff only; clients never see the calendar.
    Route::middleware('staff')->group(function () {
        Route::get('/google/calendar/connect', [GoogleCalendarController::class, 'connect'])->name('google-calendar.connect');
        Route::get('/google/calendar/callback', [GoogleCalendarController::class, 'callback'])->name('google-calendar.callback');
    });

    // Two-factor, required of all staff: where they're sent until it's set
    // up (RequireTwoFactor), and where it's managed from then on is Profile.
    Route::get('/security/setup', [SecurityPageController::class, 'setup'])->name('security.setup');

    // Open to all staff -- each page controller scopes its own data by
    // permission (assigned projects only, without all_projects).
    Route::get('/projects', [ProjectPageController::class, 'index'])->name('projects.index');
    Route::get('/projects/archived', [ProjectPageController::class, 'archived'])->middleware('permission:all_projects')->name('projects.archived');
    Route::get('/projects/{project}', [ProjectPageController::class, 'show'])->name('projects.show');

    Route::get('/time-entries', [TimePageController::class, 'index'])->name('time.index');
    Route::get('/timesheets', [TimePageController::class, 'weekly'])->name('timesheets.index');

    Route::get('/profile', [ProfilePageController::class, 'index'])->name('profile.index');

    // Chat: the studio's own channels and direct messages. Every staff
    // member, never a client: the web guard by name (not whichever is the
    // default), the `staff` middleware, then the policies.
    Route::middleware(['auth:web', 'staff'])->group(function () {
        Route::get('/chat', [ChatPageController::class, 'index'])->name('chat.index');
        Route::get('/chat/{conversation}', [ChatPageController::class, 'show'])->name('chat.show');
        Route::get('/chat/attachments/{attachment}', [ChatAttachmentController::class, 'show'])->name('chat.attachments.show');
        Route::get('/chat/attachments/{attachment}/thumbnail', [ChatAttachmentController::class, 'thumbnail'])->name('chat.attachments.thumbnail');
        Route::get('/chat/attachments/{attachment}/display', [ChatAttachmentController::class, 'display'])->name('chat.attachments.display');
    });

    // A task's file, for staff who can see the task. The web guard by
    // name: clients have their own door (portal.task-files.show).
    Route::get('/task-files/{file}', [TaskFileController::class, 'show'])->middleware('auth:web')->name('task-files.show');
    Route::get('/project-files/{file}', [ProjectFileController::class, 'show'])->middleware('auth:web')->name('project-files.show');

    // Each part of the studio behind its permission (config/permissions.php).
    // A super admin has them all; settings and team are theirs alone.
    Route::middleware('permission:clients')->group(function () {
        Route::get('/clients', [ClientPageController::class, 'index'])->name('clients.index');
        Route::get('/clients/{company}', [ClientPageController::class, 'show'])->name('clients.show');
        Route::get('/clients/{company}/portal-preview', [PortalPreviewController::class, 'start'])->name('clients.portal-preview');
    });

    Route::middleware('permission:client_updates')->group(function () {
        Route::get('/client-updates', [ClientUpdatePageController::class, 'index'])->name('client-updates.index');
        Route::get('/client-updates/{clientUpdate}', [ClientUpdatePageController::class, 'show'])->name('client-updates.show');
    });

    Route::middleware('permission:invoices')->group(function () {
        Route::get('/invoices', [InvoicePageController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/{invoice}/pdf', [InvoicePageController::class, 'pdf'])->name('invoices.pdf');
        Route::get('/invoices/{invoice}', [InvoicePageController::class, 'show'])->name('invoices.show');
        Route::get('/alerts', [AlertPageController::class, 'index'])->name('alerts.index');
    });

    Route::middleware('permission:proposals')->group(function () {
        Route::get('/proposals', [ProposalPageController::class, 'index'])->name('proposals.index');
        Route::get('/proposals/create', [ProposalPageController::class, 'create'])->name('proposals.create');
        Route::get('/proposals/{proposal}/edit', [ProposalPageController::class, 'edit'])->name('proposals.edit');
    });

    Route::middleware('permission:bookkeeping')->group(function () {
        Route::get('/bookkeeping', [BookkeepingPageController::class, 'index'])->name('bookkeeping.index');
        Route::get('/bookkeeping/sales-tax', [BookkeepingPageController::class, 'salesTax'])->name('bookkeeping.sales-tax');
        Route::get('/bookkeeping/sales-tax.csv', [BookkeepingPageController::class, 'salesTaxCsv'])->name('bookkeeping.sales-tax.csv');
        Route::get('/bookkeeping/invoice-categories', [BookkeepingPageController::class, 'invoiceCategories'])->name('bookkeeping.invoice-categories');
        Route::get('/bookkeeping/invoice-categories.csv', [BookkeepingPageController::class, 'invoiceCategoriesCsv'])->name('bookkeeping.invoice-categories.csv');
        Route::get('/bookkeeping/hosting', [BookkeepingPageController::class, 'hosting'])->name('bookkeeping.hosting');
        Route::get('/bookkeeping/hosting.csv', [BookkeepingPageController::class, 'hostingCsv'])->name('bookkeeping.hosting.csv');
        Route::get('/bookkeeping/hosting/servers', [BookkeepingPageController::class, 'hostingServers'])->name('bookkeeping.hosting.servers');
        Route::get('/bookkeeping/profit-loss', [BookkeepingPageController::class, 'profitLoss'])->name('bookkeeping.profit-loss');
        Route::get('/bookkeeping/profit-loss.csv', [BookkeepingPageController::class, 'profitLossCsv'])->name('bookkeeping.profit-loss.csv');
        Route::get('/bookkeeping/invoices.csv', [BookkeepingPageController::class, 'invoicesCsv'])->name('bookkeeping.invoices.csv');
        Route::get('/bookkeeping/expenses.csv', [BookkeepingPageController::class, 'expensesCsv'])->name('bookkeeping.expenses.csv');
        Route::get('/bookkeeping/accounts', [LedgerPageController::class, 'accounts'])->name('bookkeeping.accounts');
        Route::get('/bookkeeping/journal', [LedgerPageController::class, 'journal'])->name('bookkeeping.journal');
        Route::get('/bookkeeping/reconcile', [ReconciliationPageController::class, 'index'])->name('bookkeeping.reconcile');
        Route::get('/bookkeeping/reconcile/{reconciliation}.csv', [ReconciliationPageController::class, 'csv'])->name('bookkeeping.reconcile.csv');
        Route::get('/bookkeeping/reconcile/{reconciliation}/statement', [ReconciliationPageController::class, 'statement'])->name('bookkeeping.reconcile.statement');
        // One that's been dropped goes back to the list, not a dead end
        // (the installed app has no address bar to leave by).
        Route::get('/bookkeeping/reconcile/{reconciliation}', [ReconciliationPageController::class, 'show'])->name('bookkeeping.reconcile.show')
            ->missing(fn () => redirect()->route('bookkeeping.reconcile'));
        Route::prefix('/bookkeeping/ledger')->name('bookkeeping.ledger.')->controller(LedgerReportPageController::class)->group(function () {
            Route::get('/general-ledger', 'generalLedger')->name('general-ledger');
            Route::get('/general-ledger.csv', 'generalLedgerCsv')->name('general-ledger.csv');
            Route::get('/trial-balance', 'trialBalance')->name('trial-balance');
            Route::get('/trial-balance.csv', 'trialBalanceCsv')->name('trial-balance.csv');
            Route::get('/profit-loss', 'profitLoss')->name('profit-loss');
            Route::get('/profit-loss.csv', 'profitLossCsv')->name('profit-loss.csv');
            Route::get('/expenses-by-month', 'expensesByMonth')->name('expenses-by-month');
            Route::get('/expenses-by-month.csv', 'expensesByMonthCsv')->name('expenses-by-month.csv');
            Route::get('/balance-sheet', 'balanceSheet')->name('balance-sheet');
            Route::get('/balance-sheet.csv', 'balanceSheetCsv')->name('balance-sheet.csv');
        });
    });

    Route::middleware('permission:expenses')->get('/expenses', [ExpensePageController::class, 'index'])->name('expenses.index');
    Route::middleware('permission:expenses')->group(function () {
        Route::get('/expenses/vendors', [VendorPageController::class, 'index'])->name('vendors.index');
        Route::get('/expenses/vendors/1099.csv', [VendorPageController::class, 'csv'])->name('vendors.csv');
        Route::get('/expenses/vendors/{vendor}/w9', [VendorController::class, 'showW9'])->name('vendors.w9');
    });

    Route::middleware('permission:services')->get('/services', [ServicePageController::class, 'index'])->name('services.index');

    Route::middleware('permission:team')->get('/users', [UserPageController::class, 'index'])->name('users.index');

    Route::middleware('permission:settings')->group(function () {
        Route::get('/settings', [SettingsPageController::class, 'index'])->name('settings.index');
        // Plaid's redirect for OAuth banks (PLAID_REDIRECT_URI points here).
        Route::get('/settings/bank-feed-return', [SettingsPageController::class, 'bankFeedReturn'])->name('settings.bank-feed-return');
        // The contract proposals link to, as uploaded (Settings → Proposals).
        Route::get('/settings/contract', [StudioContractController::class, 'show'])->name('settings.contract');

        // The proposal, invoice and notification emails as they're sent,
        // for styling the templates.
        if (app()->isLocal()) {
            Route::get('/dev/mail/proposal/{proposal?}', [ProposalController::class, 'emailBrowserPreview'])->name('dev.mail.proposal');
            Route::get('/dev/mail/invoice/{invoice?}', [InvoiceController::class, 'emailBrowserPreview'])->name('dev.mail.invoice');
            Route::get('/dev/mail/notification/{type?}', [NotificationPreviewController::class, 'show'])->name('dev.mail.notification');
            // Every part a reconciliation page can show, with sample
            // figures, for styling (Pages/Dev/ReconcilePreview).
            Route::get('/dev/reconcile', fn () => Inertia::render('Dev/ReconcilePreview'))->name('dev.reconcile');
        }

        // Live reference for the shared button/card/field/table classes in
        // resources/css/components.css -- see that file's banner comment.
        Route::get('/style-guide', fn () => Inertia::render('Dev/StyleGuide'))->name('style-guide');
    });
});

// Client Hub -- entirely separate guard/session from staff auth above.
Route::prefix('portal')->name('portal.')->group(function () {
    Route::middleware('guest:client')->group(function () {
        Route::get('/login', [PortalAuthController::class, 'showRequest'])->name('login');
        Route::post('/login', [PortalAuthController::class, 'sendLink'])->middleware('throttle:magic-link')->name('login.send');
    });

    // Signed, not guest-gated -- a client may click a fresh link while an
    // older session/tab is still open, and the signature is the real gate.
    // Opening the link only shows a Sign in button (mail scanners open
    // links too); pressing it -- a POST to the same signed URL -- signs in.
    Route::get('/login/verify/{contactId}/{token}', [PortalAuthController::class, 'confirm'])->name('verify');
    Route::post('/login/verify/{contactId}/{token}', [PortalAuthController::class, 'verify'])->name('verify.submit');

    Route::middleware(['auth:client', 'portal.access', 'portal.preview'])->group(function () {
        Route::post('/logout', [PortalAuthController::class, 'logout'])->name('logout');
        Route::post('/preview/exit', [PortalPreviewController::class, 'exit'])->name('preview.exit');
        Route::get('/', [PortalPageController::class, 'index'])->name('dashboard');
        Route::get('/proposals', [PortalPageController::class, 'proposals'])->name('proposals.index');
        Route::get('/invoices', [PortalPageController::class, 'invoices'])->name('invoices.index');
        Route::get('/contacts', [PortalPageController::class, 'contacts'])->name('contacts.index');
        Route::get('/projects/{project}', [PortalPageController::class, 'show'])->name('projects.show');
        Route::get('/task-files/{file}', [PortalTaskFileController::class, 'show'])->name('task-files.show');
        Route::get('/profile', [PortalProfilePageController::class, 'index'])->name('profile.index');
    });
});
