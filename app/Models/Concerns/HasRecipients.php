<?php

namespace App\Models\Concerns;

use App\Models\Contact;
use Illuminate\Database\Eloquent\Collection;

// Who an invoice or proposal goes to: the client's contacts picked for it
// (contact_ids, in the order picked), else the model's defaults
// (defaultRecipients). contact_id is kept as the first of them -- the
// greeting's name, and older code that wants one contact. Needs the
// company's contacts loaded (company.contacts) to avoid extra queries.
trait HasRecipients
{
    public static function bootHasRecipients(): void
    {
        static::saving(function (self $model) {
            if ($model->isDirty('contact_ids')) {
                $ids = array_values(array_unique(array_map('intval', $model->contact_ids ?? [])));
                $model->contact_ids = $ids ?: null;
                $model->contact_id = $ids[0] ?? null;
            } elseif ($model->isDirty('contact_id')) {
                // Set the old way (one contact): that one alone.
                $model->contact_ids = $model->contact_id ? [(int) $model->contact_id] : null;
            }
        });
    }

    /** The contacts it goes to when none were picked. */
    abstract protected function defaultRecipients(): Collection;

    /** @return Collection<int, Contact> */
    public function recipients(): Collection
    {
        $ids = $this->contact_ids ?: ($this->contact_id ? [$this->contact_id] : []);
        if ($ids === []) {
            return $this->defaultRecipients();
        }
        $contacts = $this->company->contacts->keyBy('id');

        return new Collection(collect($ids)->map(fn ($id) => $contacts->get($id))->filter()->values()->all());
    }

    /** Their email addresses (those that have one), once each. @return list<string> */
    public function recipientEmails(): array
    {
        return $this->recipients()->pluck('email')->filter()->unique()->values()->all();
    }

    // For the send dialogs: who it goes to (name, email).
    protected function getRecipientListAttribute(): array
    {
        return $this->recipients()->map(fn (Contact $c) => ['id' => $c->id, 'name' => $c->name, 'email' => $c->email])->values()->all();
    }
}
