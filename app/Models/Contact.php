<?php

namespace App\Models;

use App\Support\AvatarProcessor;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;

#[Hidden(['remember_token', 'avatar_path'])]
class Contact extends Model implements AuthenticatableContract
{
    use AuthenticatableTrait, Notifiable;

    protected $fillable = ['company_id', 'name', 'email', 'phone', 'role', 'is_primary', 'is_billing', 'is_hosting', 'avatar_path'];

    protected $appends = ['has_portal_access', 'avatar_url'];

    protected $casts = [
        'is_primary' => 'boolean',
        'is_billing' => 'boolean',
        'is_hosting' => 'boolean',
        'updates_unsubscribed_at' => 'datetime',
        'portal_invited_at' => 'datetime',
        'remember_token_issued_at' => 'datetime',
        'last_login_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function magicLinks(): HasMany
    {
        return $this->hasMany(ContactMagicLink::class);
    }

    public function hasPortalAccess(): bool
    {
        return $this->portal_invited_at !== null;
    }

    protected function getHasPortalAccessAttribute(): bool
    {
        return $this->hasPortalAccess();
    }

    // Invoices in the Client Hub are for the people who pay them: the
    // company's billing contacts and its primary contact.
    public function canViewInvoices(): bool
    {
        return $this->is_billing || $this->is_primary;
    }

    // Never a raw disk URL -- see User::getAvatarUrlAttribute() for why.
    protected function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar_path ? route('avatars.contact', [$this, 'v' => AvatarProcessor::version($this->avatar_path)]) : null;
    }

    // Client access is whole-company, not per-project -- every contact
    // invited to the portal sees every project their company has.
    public function visibleProjects()
    {
        return Project::where('company_id', $this->company_id);
    }

    public function canAccessProject(Project $project): bool
    {
        return $this->hasPortalAccess() && $this->company_id === $project->company_id;
    }
}
