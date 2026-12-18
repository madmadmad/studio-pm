<?php

namespace App\Services;

use App\Jobs\SendClientUpdateJob;
use App\Models\ClientUpdate;
use App\Models\ClientUpdateRecipient;
use App\Models\Company;
use App\Models\Contact;
use App\Models\HostingServer;
use App\Support\RichText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Who a client update can go to, and sending one. Only hosting contacts
// with an email who haven't unsubscribed are ever sent to.
class ClientUpdates
{
    // For the page: each client with a hosting contact, and its hosting
    // contacts (an unsubscribed one shown, but not pickable); the servers,
    // with the clients on each, to pick everyone on one; and clients who
    // have hosting but no hosting contact with an email, to fix.
    public static function audience(): array
    {
        $contacts = Contact::where('is_hosting', true)->with('company:id,name')->orderBy('name')->get();
        $companies = $contacts->groupBy('company_id')
            ->map(fn (Collection $group) => [
                'id' => $group->first()->company_id,
                'name' => $group->first()->company?->name ?? 'No client',
                'contacts' => $group->map(fn (Contact $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'email' => $c->email,
                    'role' => $c->role,
                    'unsubscribed_at' => $c->updates_unsubscribed_at?->toDateString(),
                ])->values(),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        $servers = HostingServer::with('sites')->orderBy('label')->get()
            ->map(fn (HostingServer $s) => [
                'id' => $s->id,
                'label' => $s->label,
                'company_ids' => collect([$s->company_id, ...$s->sites->pluck('company_id')])->filter()->unique()->values(),
            ])
            ->filter(fn (array $s) => $s['company_ids']->isNotEmpty())->values();

        $reachable = $contacts->filter(fn (Contact $c) => self::reachable($c))->pluck('company_id')->unique();
        $hosted = $servers->pluck('company_ids')->flatten()->unique();
        $missing = Company::whereIn('id', $hosted->diff($reachable))->orderBy('name')->get(['id', 'name']);

        return ['companies' => $companies, 'servers' => $servers, 'missing' => $missing];
    }

    public static function reachable(Contact $contact): bool
    {
        return $contact->is_hosting && filled($contact->email) && ! $contact->updates_unsubscribed_at;
    }

    // The contacts of those picked it can go to now.
    /** @return Collection<int, Contact> */
    public static function eligible(array $contactIds): Collection
    {
        return Contact::whereIn('id', $contactIds)->with('company:id,name')->get()
            ->filter(fn (Contact $c) => self::reachable($c))->values();
    }

    // Sends it: one recipient row and one queued email for each contact it
    // can go to. $expected is the count the person confirmed; if who it
    // would go to has changed since, nothing is sent. Once only.
    public static function send(ClientUpdate $update, int $expected, int $userId): ClientUpdate
    {
        $recipients = DB::transaction(function () use ($update, $expected, $userId) {
            $update = ClientUpdate::lockForUpdate()->findOrFail($update->id);
            if (! $update->isDraft()) {
                throw ValidationException::withMessages(['update' => 'This update has already been sent.']);
            }
            if (trim($update->subject) === '' || RichText::isBlank($update->body)) {
                throw ValidationException::withMessages(['update' => 'Give it a subject and a message first.']);
            }
            $contacts = self::eligible($update->contact_ids ?? []);
            if ($contacts->isEmpty()) {
                throw ValidationException::withMessages(['update' => 'Pick at least one hosting contact.']);
            }
            if ($contacts->count() !== $expected) {
                throw ValidationException::withMessages(['update' => "It would now go to {$contacts->count()} contacts, not {$expected}. Check the list and send again."]);
            }

            $update->update(['status' => ClientUpdate::SENT, 'sent_at' => now(), 'sent_by' => $userId]);

            return $contacts->map(fn (Contact $c) => $update->recipients()->create([
                'contact_id' => $c->id,
                'company_id' => $c->company_id,
                'name' => $c->name,
                'email' => $c->email,
                'company_name' => $c->company?->name,
                'status' => ClientUpdateRecipient::PENDING,
            ]));
        });

        $recipients->each(fn (ClientUpdateRecipient $r) => SendClientUpdateJob::dispatch($r->id));

        return $update->fresh();
    }

    // The emails that failed, tried once more.
    public static function retryFailed(ClientUpdate $update): int
    {
        $failed = $update->recipients()->where('status', ClientUpdateRecipient::FAILED)->get();
        $failed->each(function (ClientUpdateRecipient $r) {
            $r->update(['status' => ClientUpdateRecipient::PENDING, 'error' => null]);
            SendClientUpdateJob::dispatch($r->id);
        });

        return $failed->count();
    }

    // For the page: the update and, once sent, how each email went.
    public static function detail(ClientUpdate $update): array
    {
        $update->loadMissing('sender:id,name', 'creator:id,name');

        return [
            'id' => $update->id,
            'subject' => $update->subject,
            'body' => $update->body ?? '',
            'contact_ids' => array_map('intval', $update->contact_ids ?? []),
            'status' => $update->status,
            'sent_at' => $update->sent_at?->toIso8601String(),
            'sent_by' => $update->sender?->name,
            'created_by' => $update->creator?->name,
            'updated_at' => $update->updated_at?->toIso8601String(),
            'recipients' => $update->isDraft() ? [] : $update->recipients()->get()
                ->map(fn (ClientUpdateRecipient $r) => $r->only('id', 'name', 'email', 'company_id', 'company_name', 'status', 'error', 'sent_at'))->values(),
        ];
    }
}
