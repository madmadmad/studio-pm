<?php

namespace App\Mail;

use App\Models\ClientUpdate;
use App\Models\StudioProfile;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mailer\Bridge\Postmark\Transport\MessageStreamHeader;
use Symfony\Component\Mime\Email;

// A client update as one person gets it: the studio's logo, the message
// (with :first_name and :company filled in), and a link to stop. $unsubscribeUrl is null for a preview
// or a test, which shows where the link goes. A real send also carries
// the List-Unsubscribe headers, so mail apps offer their own button, and
// goes on Postmark's broadcast stream when one is set up
// (POSTMARK_BROADCAST_STREAM).
class ClientUpdateEmail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $emailSubject,
        public string $body,
        public ?string $name,
        public ?string $company,
        public ?string $unsubscribeUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        $replyTo = StudioProfile::current()->email;

        return new Envelope(
            subject: ClientUpdate::subjectFor($this->emailSubject, $this->name, $this->company),
            replyTo: $replyTo ? [$replyTo] : [],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.client-update',
            with: [
                'studio' => StudioProfile::current(),
                'messageHtml' => ClientUpdate::messageHtml($this->body, $this->name, $this->company),
                'unsubscribeUrl' => $this->unsubscribeUrl,
            ],
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->unsubscribeUrl ? [
            'List-Unsubscribe' => "<{$this->unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ] : []);
    }

    public function build(): static
    {
        $stream = config('services.postmark.broadcast_stream');
        if ($this->unsubscribeUrl && $stream) {
            $this->withSymfonyMessage(fn (Email $message) => $message->getHeaders()->add(new MessageStreamHeader($stream)));
        }

        return $this;
    }
}
