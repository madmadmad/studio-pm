<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One email of a client update: who it went to, as they were when it was
// sent, and whether it went (SendClientUpdateJob).
class ClientUpdateRecipient extends Model
{
    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    // Unsubscribed between the send and the email going out.
    public const SKIPPED = 'skipped';

    protected $fillable = ['client_update_id', 'contact_id', 'company_id', 'name', 'email', 'company_name', 'status', 'error', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime'];

    public function clientUpdate(): BelongsTo
    {
        return $this->belongsTo(ClientUpdate::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
