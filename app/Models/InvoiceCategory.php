<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// What an invoice is for, beyond project work (Hosting...). An invoice with
// no category is project work -- PROJECT_WORK is how that reads.
class InvoiceCategory extends Model
{
    public const PROJECT_WORK = 'Project work';

    protected $fillable = ['name', 'revenue_account_id'];

    // Where its invoices' income posts, when a line doesn't say otherwise.
    public function revenueAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'revenue_account_id');
    }

    // Whether it bills costs on at cost (it posts to an expense account, as
    // Shared Costs does): a cost recovery, not income, and never taxed
    // (CPA, Nov 30 2026).
    public static function recoversCosts(?int $id): bool
    {
        $accountId = $id ? static::whereKey($id)->value('revenue_account_id') : null;

        return $accountId !== null && Account::whereKey($accountId)->value('type') === Account::EXPENSE;
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'category_id');
    }
}
