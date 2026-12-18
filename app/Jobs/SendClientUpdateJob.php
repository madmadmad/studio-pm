<?php

namespace App\Jobs;

use App\Mail\ClientUpdateEmail;
use App\Models\ClientUpdateRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

// One email of a client update. Only once: a recipient already sent (or
// skipped) is left alone, so a retry never sends twice. A contact who
// unsubscribed since the send was started is skipped. A failure is noted
// on the recipient, for the team to retry from the update's page.
class SendClientUpdateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $recipientId) {}

    public function handle(): void
    {
        $recipient = ClientUpdateRecipient::with('clientUpdate', 'contact')->find($this->recipientId);
        if (! $recipient || $recipient->status !== ClientUpdateRecipient::PENDING) {
            return;
        }
        if ($recipient->contact?->updates_unsubscribed_at) {
            $recipient->update(['status' => ClientUpdateRecipient::SKIPPED, 'error' => 'Unsubscribed before it went out.']);

            return;
        }

        $update = $recipient->clientUpdate;
        try {
            Mail::to(new Address($recipient->email, $recipient->name))->send(new ClientUpdateEmail(
                $update->subject,
                (string) $update->body,
                $recipient->name,
                $recipient->company_name,
                $recipient->contact_id ? URL::signedRoute('client-updates.unsubscribe', ['contact' => $recipient->contact_id]) : null,
            ));
            $recipient->update(['status' => ClientUpdateRecipient::SENT, 'error' => null, 'sent_at' => now()]);
        } catch (Throwable $e) {
            $recipient->update(['status' => ClientUpdateRecipient::FAILED, 'error' => mb_substr($e->getMessage(), 0, 250)]);
            report($e);
        }
    }
}
