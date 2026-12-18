<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ClientUpdate;
use App\Services\ClientUpdates;
use Inertia\Inertia;
use Inertia\Response;

// The Client updates pages: the list (drafts first, then sent, newest
// first) and one update -- its editor while a draft, what went to whom
// once sent.
class ClientUpdatePageController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('ClientUpdates/Index', [
            'updates' => ClientUpdate::withCount('recipients')->orderByRaw("status = 'draft' desc")->latest('sent_at')->latest('id')->get()
                ->map(fn (ClientUpdate $u) => [
                    'id' => $u->id,
                    'subject' => $u->subject,
                    'status' => $u->status,
                    'sent_at' => $u->sent_at?->toIso8601String(),
                    'updated_at' => $u->updated_at?->toIso8601String(),
                    'picked' => count($u->contact_ids ?? []),
                    'recipients' => $u->recipients_count,
                ]),
        ]);
    }

    public function show(ClientUpdate $clientUpdate): Response
    {
        return Inertia::render('ClientUpdates/Show', [
            'update' => ClientUpdates::detail($clientUpdate),
            'audience' => $clientUpdate->isDraft() ? ClientUpdates::audience() : null,
        ]);
    }
}
