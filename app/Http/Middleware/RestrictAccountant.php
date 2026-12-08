<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// The accountant's whole app is this list: Bookkeeping (every report and
// export), invoices and expenses to look at (an invoice, its PDF, a
// receipt, a pay run's payroll report), posting and reversing journal entries, their alerts and
// Appearance, and signing out. Anything else -- a page or an action,
// existing or added later -- is closed to them: a page sends them to
// Bookkeeping, anything else is refused. Everyone else passes straight
// through. Sits on the staff app's web and API route groups.
class RestrictAccountant
{
    // [method, route URI]; a trailing * matches anything after it.
    private const ALLOWED = [
        ['GET', 'bookkeeping'],
        ['GET', 'bookkeeping/*'],
        ['GET', 'invoices'],
        ['GET', 'invoices/{invoice}'],
        ['GET', 'invoices/{invoice}/pdf'],
        ['GET', 'expenses'],
        // Vendors and the 1099 list, with each vendor's W-9.
        ['GET', 'expenses/vendors'],
        ['GET', 'expenses/vendors/1099.csv'],
        ['GET', 'expenses/vendors/{vendor}/w9'],
        ['GET', 'alerts'],
        ['POST', 'logout'],

        ['GET', 'api/invoices/{invoice}'],
        ['GET', 'api/invoice-categories'],
        ['GET', 'api/expenses/{expense}/receipt'],
        ['GET', 'api/payroll-runs/{payrollRun}/report'],
        ['GET', 'api/bookkeeping/*'],
        ['GET', 'api/transactions'],
        ['POST', 'api/journal-entries'],
        ['POST', 'api/journal-entries/{journalEntry}/reverse'],
        // Journal entries drafted through the studio connector, to post or discard.
        ['POST', 'api/journal-drafts/{journalEntryDraft}/post'],
        ['POST', 'api/journal-drafts/{journalEntryDraft}/discard'],
        ['POST', 'api/notifications/read-all'],
        ['POST', 'api/notifications/{notification}/read'],
        ['PATCH', 'api/profile/appearance'],
        // An open app checking in, and what it noticed (ClientSessionController).
        ['GET', 'api/session'],
        ['POST', 'api/session/events'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isAccountant() || $this->allowed($request)) {
            return $next($request);
        }

        if ($request->isMethod('GET') && ! $request->expectsJson() && ! $request->is('api/*')) {
            return redirect('/bookkeeping');
        }

        abort(403, 'Not available to the accountant.');
    }

    private function allowed(Request $request): bool
    {
        $method = $request->method() === 'HEAD' ? 'GET' : $request->method();
        $uri = $request->route()?->uri() ?? '';

        foreach (self::ALLOWED as [$allowedMethod, $pattern]) {
            if ($method !== $allowedMethod) {
                continue;
            }
            if (str_ends_with($pattern, '*') ? str_starts_with($uri, rtrim($pattern, '*')) : $uri === $pattern) {
                return true;
            }
        }

        return false;
    }
}
