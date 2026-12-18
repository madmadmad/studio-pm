<?php

namespace App\Models;

use App\Services\EmailTemplates;
use App\Support\RichText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// One message about the servers to the hosting contacts picked for it
// (ClientUpdates page). A draft until it's sent; then each email is a
// ClientUpdateRecipient.
class ClientUpdate extends Model
{
    public const DRAFT = 'draft';

    public const SENT = 'sent';

    protected $fillable = ['subject', 'body', 'contact_ids', 'status', 'created_by', 'sent_by', 'sent_at'];

    protected $casts = [
        'contact_ids' => 'array',
        'sent_at' => 'datetime',
    ];

    public function recipients(): HasMany
    {
        return $this->hasMany(ClientUpdateRecipient::class)->orderBy('company_name')->orderBy('name');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    // The message for one person, safe to print: the editor's HTML with
    // only its own tags, styled inline for mail apps, and :first_name and
    // :company filled in.
    public static function messageHtml(?string $body, ?string $name, ?string $company): string
    {
        return strtr(RichText::toEmailHtml($body), [
            ':first_name' => e(EmailTemplates::firstName($name)),
            ':company' => e((string) $company),
        ]);
    }

    // The subject for one person, with the same placeholders.
    public static function subjectFor(string $subject, ?string $name, ?string $company): string
    {
        return strtr($subject, [':first_name' => EmailTemplates::firstName($name), ':company' => (string) $company]);
    }
}
