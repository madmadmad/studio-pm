<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

// The link at the foot of a client update (signed, for one contact). It
// opens a page with a button: mail scanners open every link in an email,
// and mustn't unsubscribe anyone. The button posts here; so does a mail
// app's own unsubscribe button (List-Unsubscribe-Post, one click), which
// gets a plain 200.
class ClientUpdateUnsubscribeController extends Controller
{
    public function show(Request $request, Contact $contact): InertiaResponse
    {
        return Inertia::render('Public/UpdatesUnsubscribe', [
            'action' => $request->fullUrl(),
            'email' => $contact->email,
            'done' => $contact->updates_unsubscribed_at !== null,
        ]);
    }

    public function store(Request $request, Contact $contact)
    {
        if (! $contact->updates_unsubscribed_at) {
            $contact->forceFill(['updates_unsubscribed_at' => now()])->save();
        }

        return $request->header('X-Inertia') ? back() : response('Unsubscribed.', 200);
    }
}
