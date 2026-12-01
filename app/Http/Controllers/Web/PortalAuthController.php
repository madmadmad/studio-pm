<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Notifications\ClientMagicLink;
use App\Services\MagicLinkBroker;
use App\Services\MagicLinkResult;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class PortalAuthController extends Controller
{
    public function __construct(protected MagicLinkBroker $links) {}

    public function showRequest(): Response
    {
        return Inertia::render('Portal/Auth/RequestLink');
    }

    public function sendLink(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        $contact = Contact::where('email', $data['email'])->whereNotNull('portal_invited_at')->first();

        if ($contact) {
            $url = $this->links->issueSignedUrl($contact);
            $contact->notify(new ClientMagicLink($url));
        }

        // Same response whether or not the email matched a portal contact --
        // this endpoint must not reveal who has portal access.
        return back()->with('status', 'If that email has portal access, a sign-in link is on its way.');
    }

    // The emailed link opens a page with a Sign in button; it doesn't sign
    // anyone in. Microsoft 365 (Mercy College's mail, Dec 2026) opens every
    // link in an email before the client does, and used to spend the
    // one-time link -- signing its scanner in -- so the client's own click
    // always found it used. Scanners don't press buttons.
    public function confirm(Request $request, int $contactId, string $token)
    {
        $contact = $this->linkContact($request, $contactId);
        $result = $contact ? $this->links->check($contact, $token) : MagicLinkResult::Invalid;

        if ($result !== MagicLinkResult::Valid) {
            return $this->invalid($result);
        }

        return Inertia::render('Portal/Auth/ConfirmSignIn', ['action' => $request->fullUrl()]);
    }

    public function verify(Request $request, int $contactId, string $token)
    {
        $contact = $this->linkContact($request, $contactId);
        $result = $contact ? $this->links->consume($contact, $token) : MagicLinkResult::Invalid;

        if ($result !== MagicLinkResult::Valid) {
            return $this->invalid($result);
        }

        $contact->forceFill([
            'remember_token_issued_at' => now(),
            'last_login_at' => now(),
        ])->save();

        Auth::guard('client')->login($contact, remember: true);
        $request->session()->regenerate();

        // The redirect target rides in the signed URL (e.g. straight to a
        // message thread from an email notification), so it's already
        // tamper-proof -- still constrain it to the portal itself as
        // defense in depth against ever becoming an open redirect.
        $redirect = $request->query('redirect');
        if ($redirect && str_starts_with($redirect, '/portal/')) {
            return redirect($redirect);
        }

        return redirect('/portal');
    }

    // The contact a signed link is for -- or null when the signature's bad,
    // or their access has gone since (a message email's link lasts three
    // days, and mustn't get someone back in after access was revoked).
    private function linkContact(Request $request, int $contactId): ?Contact
    {
        if (! $request->hasValidSignature()) {
            return null;
        }
        $contact = Contact::find($contactId);

        return $contact && $contact->hasPortalAccess() ? $contact : null;
    }

    private function invalid(MagicLinkResult $result)
    {
        return Inertia::render('Portal/Auth/LinkInvalid', ['reason' => match ($result) {
            MagicLinkResult::AlreadyUsed => 'used',
            MagicLinkResult::Expired => 'expired',
            default => 'invalid',
        }]);
    }

    public function logout(Request $request)
    {
        // A staff preview ends without touching the staff session.
        if ($request->session()->has('portal_preview')) {
            return app(PortalPreviewController::class)->exit($request);
        }

        Auth::guard('client')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/portal/login');
    }
}
