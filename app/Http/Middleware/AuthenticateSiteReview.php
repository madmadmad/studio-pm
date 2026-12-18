<?php

namespace App\Http\Middleware;

use App\Models\SiteReview;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// The embed's API (routes/embed.php), called from a client's dev site. The
// review's token (X-Review-Token) is the whole of the access, and the page
// must be on one of that review's allowed origins: only then does the
// answer carry Access-Control-Allow-Origin, for that origin alone. No
// cookies either way, so nobody's studio session is ever involved.
//
// These routes sit outside /api, so the app-wide CORS config (api/*)
// never answers for them.
class AuthenticateSiteReview
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');

        // A preflight can't carry the token, so it's answered for any origin
        // some active review allows; the real request is checked in full.
        if ($request->isMethod('OPTIONS')) {
            $allowed = $origin && SiteReview::where('is_active', true)->get(['allowed_origins'])
                ->contains(fn (SiteReview $review) => $review->allowsOrigin($origin));

            return $allowed ? $this->cors(response()->noContent(), $origin, preflight: true) : response()->noContent(403);
        }

        $token = (string) $request->headers->get('X-Review-Token', '');
        $review = $token !== '' ? SiteReview::with('project')->where('token', $token)->first() : null;

        if (! $review || ! $review->allowsOrigin($origin)) {
            // No CORS header: the page can't read why, and needn't.
            return response()->json(['message' => 'This review link isn’t valid here.'], 401);
        }

        if (! $review->is_active) {
            return $this->cors(response()->json(['message' => 'This review has been closed.', 'closed' => true], 403), $origin);
        }

        $request->attributes->set('siteReview', $review);

        return $this->cors($next($request), $origin);
    }

    private function cors(Response $response, string $origin, bool $preflight = false): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Vary', 'Origin');

        if ($preflight) {
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PATCH, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Review-Token');
            $response->headers->set('Access-Control-Max-Age', '600');
        }

        return $response;
    }
}
