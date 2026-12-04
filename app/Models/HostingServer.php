<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// A Linode server on one of the hosting accounts, and who its cost is
// for: a client, Not billed, or shared between its sites' clients.
// Unassigned until someone says which -- its bills wait till then.
class HostingServer extends Model
{
    protected $fillable = ['account', 'linode_id', 'label', 'company_id', 'not_billed', 'shared', 'last_billed_on'];

    protected $casts = [
        'linode_id' => 'integer',
        'not_billed' => 'boolean',
        'shared' => 'boolean',
        'last_billed_on' => 'date',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function sites(): HasMany
    {
        return $this->hasMany(HostingServerSite::class)->orderBy('name');
    }

    // Seen on an invoice dated $date: keeps the latest.
    public function billedOn(string $date): void
    {
        $date = substr($date, 0, 10);
        if (! $this->last_billed_on || $this->last_billed_on->toDateString() < $date) {
            $this->update(['last_billed_on' => $date]);
        }
    }

    public function isAssigned(): bool
    {
        return $this->company_id !== null || $this->not_billed || $this->shared;
    }

    // Who shares its cost, each once: client ids, null for Not billed.
    // Empty when it's shared but has no sites yet (not assignable).
    /** @return list<int|null> */
    public function owners(): array
    {
        if ($this->shared) {
            return $this->sites->pluck('company_id')->unique()->values()->all();
        }
        if ($this->not_billed) {
            return [null];
        }

        return $this->company_id !== null ? [$this->company_id] : [];
    }
}
