<?php

namespace App\Http\Controllers;

use App\Mail\ClientUpdateEmail;
use App\Models\ClientUpdate;
use App\Models\StudioProfile;
use App\Services\ClientUpdates;
use App\Support\RichText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

// Client updates (the Client updates permission): a draft is written and
// saved, previewed, tested on yourself, then sent once to the hosting
// contacts picked (ClientUpdates::send).
class ClientUpdateController extends Controller
{
    public function store(Request $request)
    {
        $update = ClientUpdate::create([
            'status' => ClientUpdate::DRAFT,
            'created_by' => $request->user()->id,
            'contact_ids' => [],
            'body' => StudioProfile::current()->client_update_message ?: config('client_updates.default_message'),
        ]);

        return ClientUpdates::detail($update);
    }

    // The message new updates start with, from the one being written.
    public function saveDefault(Request $request)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:100000']]);
        abort_if(RichText::isBlank($data['body']), 422, 'Write a message first.');
        StudioProfile::current()->update(['client_update_message' => $data['body']]);

        return ['saved' => true];
    }

    public function update(Request $request, ClientUpdate $clientUpdate)
    {
        abort_unless($clientUpdate->isDraft(), 422, 'This update has already been sent, so it can’t be changed.');
        $data = $this->validated($request);
        $clientUpdate->update([
            'subject' => $data['subject'] ?? '',
            'body' => $data['body'] ?? '',
            'contact_ids' => array_values(array_unique(array_map('intval', $data['contact_ids'] ?? []))),
        ]);

        return ClientUpdates::detail($clientUpdate);
    }

    public function destroy(ClientUpdate $clientUpdate)
    {
        abort_unless($clientUpdate->isDraft(), 422, 'A sent update stays, as the record of what clients were told.');
        $clientUpdate->delete();

        return response()->noContent();
    }

    // The email as the first contact picked would get it (or a sample).
    public function preview(Request $request)
    {
        $data = $this->validated($request);
        [$name, $company] = $this->sample($data['contact_ids'] ?? [], $request);

        return ['html' => (new ClientUpdateEmail($data['subject'] ?? '', $data['body'] ?? '', $name, $company))->render()];
    }

    // To the person signed in, filled in as for the first contact picked.
    public function test(Request $request, ClientUpdate $clientUpdate)
    {
        abort_if(blank($request->user()->email), 422, 'Your account has no email address.');
        abort_if(trim($clientUpdate->subject) === '', 422, 'Give it a subject first.');
        [$name, $company] = $this->sample($clientUpdate->contact_ids ?? [], $request);

        Mail::to($request->user()->email)->send(new ClientUpdateEmail('Test: '.$clientUpdate->subject, (string) $clientUpdate->body, $name, $company));

        return ['sent_to' => $request->user()->email];
    }

    public function send(Request $request, ClientUpdate $clientUpdate)
    {
        $data = $request->validate(['count' => ['required', 'integer', 'min:1']]);

        return ClientUpdates::detail(ClientUpdates::send($clientUpdate, (int) $data['count'], $request->user()->id));
    }

    public function retry(ClientUpdate $clientUpdate)
    {
        abort_if($clientUpdate->isDraft(), 422, 'This update hasn’t been sent yet.');
        ClientUpdates::retryFailed($clientUpdate);

        return ClientUpdates::detail($clientUpdate->fresh());
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:100000'],
            'contact_ids' => ['nullable', 'array', 'max:1000'],
            'contact_ids.*' => ['integer'],
        ]);
    }

    /** @return array{0: string, 1: string} */
    private function sample(array $contactIds, Request $request): array
    {
        $contact = ClientUpdates::eligible($contactIds)->first();

        return $contact ? [$contact->name, $contact->company?->name ?? ''] : [$request->user()->name, 'Your client'];
    }
}
