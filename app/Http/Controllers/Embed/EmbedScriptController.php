<?php

namespace App\Http\Controllers\Embed;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// /embed/review.js, the site review embed (built to resources/embed-dist by
// vite.embed.config.js). Served from here rather than public/ so it can say
// how to cache it: keep it, but check every time whether it's changed. Its
// address is the same on every dev site and never changes, so without this
// a browser would keep running an old copy after an update. An unchanged
// file costs a 304 and no download.
class EmbedScriptController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $path = resource_path('embed-dist/review.js');
        abort_unless(is_file($path), 404);

        $etag = '"'.md5_file($path).'"';
        $headers = [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, no-cache',
            'ETag' => $etag,
        ];

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response(file_get_contents($path), 200, $headers);
    }
}
