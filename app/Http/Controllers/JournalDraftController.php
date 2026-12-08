<?php

namespace App\Http\Controllers;

use App\Models\JournalEntryDraft;
use App\Services\JournalDrafts;
use Illuminate\Http\Request;

// Drafts waiting on Bookkeeping > Journal (made through the studio
// connector): a super admin or the accountant posts or discards each.
class JournalDraftController extends Controller
{
    public function __construct(private JournalDrafts $drafts) {}

    public function post(Request $request, JournalEntryDraft $journalEntryDraft)
    {
        abort_unless(JournalEntryDraft::canDecide($request->user()), 403, 'Only a super admin or the accountant can post a draft.');

        return $this->drafts->post($journalEntryDraft, $request->user())->load('entry', 'creator', 'decider')->summary();
    }

    public function discard(Request $request, JournalEntryDraft $journalEntryDraft)
    {
        abort_unless(JournalEntryDraft::canDecide($request->user()), 403, 'Only a super admin or the accountant can discard a draft.');

        return $this->drafts->discard($journalEntryDraft, $request->user())->load('creator', 'decider')->summary();
    }
}
