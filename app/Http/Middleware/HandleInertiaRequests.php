<?php

namespace App\Http\Middleware;

use App\Models\Account;
use App\Models\Contact;
use App\Models\InvoiceCategory;
use App\Models\StudioProfile;
use App\Models\User;
use App\Services\ChatUnread;
use App\Support\AppBadge;
use App\Support\BrandPalette;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $this->sharedUser($request),
            ],
            // A one-off notice flashed by a redirect -- "a sign-in link is on
            // its way", "your portal access has ended", Fortify's password
            // reset "we've emailed you" -- for the auth pages that show it.
            'status' => fn () => $request->hasSession() ? $request->session()->get('status') : null,
            // The studio's logo (Settings), for light and dark backgrounds --
            // every page, signed in or not (sign-in screens, public links).
            'branding' => fn () => [
                'name' => StudioProfile::brandName(),
                'logo' => StudioProfile::current()->logoUrl(),
                'logo_dark' => StudioProfile::current()->logoDarkUrl(),
            ],
            // What a new proposal starts from (config/proposals.php). Staff
            // only -- the portal never creates proposals.
            'proposalDefaults' => fn () => $request->user() instanceof Contact ? null : [
                'disclaimer' => StudioProfile::current()->proposal_disclaimer,
            ],
            // A manager's read-only look at this portal (PortalPreviewController):
            // whom it's showing, for the banner across the top.
            'portalPreview' => fn () => $request->session()->has('portal_preview') && $request->user() instanceof Contact
                ? ['contact' => $request->user()->name, 'company' => $request->user()->company?->name]
                : null,
            // The brand color's palette (BrandPalette), set on <html style> by
            // app.blade.php and kept current by app.jsx: staff see their own
            // color, a client their company's. The public invoice/proposal
            // pages pass their client's instead.
            'brand' => fn () => BrandPalette::for(match (true) {
                $request->user() instanceof Contact => $request->user()->company?->brand_color,
                $request->user() instanceof User => $request->user()->brand_color,
                default => null,
            }),
            // Chat's unread and mention totals, for the nav badge's first
            // draw (it stays current over the socket after that). Staff only.
            'chatUnread' => fn () => $request->user() instanceof User && $request->user()->isStaff() ? ChatUnread::totals($request->user()) : null,
            // Unread client message threads, which with chat's unread make
            // the installed app's icon badge (AppBadge, lib/appBadge.js).
            // Staff only.
            'clientUnread' => fn () => $request->user() instanceof User && $request->user()->isStaff() ? AppBadge::clientThreads($request->user()) : null,
            // Unread alerts, for the Alerts nav item's count. Whoever has
            // the Alerts page (invoices permission).
            'alertsUnread' => fn () => $request->user() instanceof User && $request->user()->hasPermission('invoices') ? $request->user()->unreadNotifications()->count() : null,
            // What an invoice can be categorised as, beyond project work
            // (Settings), and whether each bills costs on at cost (no tax).
            // Staff only.
            'invoiceCategories' => fn () => $request->user() instanceof Contact ? null : InvoiceCategory::with('revenueAccount:id,type')->orderBy('name')->get(['id', 'name', 'revenue_account_id'])
                ->map(fn (InvoiceCategory $c) => ['id' => $c->id, 'name' => $c->name, 'recovers_costs' => $c->revenueAccount?->type === Account::EXPENSE]),
            // The sales tax an invoice takes when it's switched on (Settings).
            // Staff only.
            'salesTax' => fn () => $request->user() instanceof Contact ? null : StudioProfile::current()->salesTax(),
        ];
    }

    // A Client Hub contact gets only what the portal screens use (the
    // header, message authorship). Sharing the whole model would send
    // whatever relations a page happened to load -- e.g. the company with
    // its payment terms and reminder settings -- to the client's browser.
    protected function sharedUser(Request $request): mixed
    {
        $user = $request->user();

        if ($user instanceof Contact) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar_url' => $user->avatar_url,
                // Whether the sidebar shows Invoices.
                'can_view_invoices' => $user->canViewInvoices(),
                'theme' => $user->theme,
            ];
        }

        // Staff: with what they're allowed to do (config/permissions.php),
        // for the sidebar, tabs and buttons -- the server enforces it too.
        return $user ? [
            ...$user->toArray(),
            'permissions' => $user->effectivePermissions(),
            // For Profile's Security section and the Team list.
            'two_factor_enabled' => $user->two_factor_confirmed_at !== null,
        ] : null;
    }
}
