<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// What to do with a bank charge whose name contains `match` (any case):
// rename it, set its category, project and vendor, make it billable -- or dismiss
// it, so it's never imported. The longest match wins, so "Google
// Workspace" beats "Google".
class ExpenseRule extends Model
{
    protected $fillable = ['match', 'name', 'category_id', 'project_id', 'vendor_id', 'is_billable', 'dismiss'];

    protected $casts = [
        'is_billable' => 'boolean',
        'dismiss' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    // The rule for a charge, from any of its names (the bank's and the
    // merchant's).
    public static function for(string ...$names): ?self
    {
        $text = mb_strtolower(implode(' ', array_filter($names)));
        if ($text === '') {
            return null;
        }

        return static::all()
            ->filter(fn (self $rule) => trim($rule->match) !== '' && str_contains($text, mb_strtolower(trim($rule->match))))
            ->sortByDesc(fn (self $rule) => mb_strlen(trim($rule->match)))
            ->first();
    }

    // Its settings, onto an expense (not saved). Billable only with a
    // project to bill.
    public function applyTo(Expense $expense): Expense
    {
        if ($this->name) {
            $expense->name = $this->name;
        }
        if ($this->category_id) {
            $expense->category_id = $this->category_id;
        }
        if ($this->project_id) {
            $expense->project_id = $this->project_id;
        }
        if ($this->vendor_id) {
            $expense->vendor_id = $this->vendor_id;
        }
        $expense->is_billable = $this->is_billable && $expense->project_id;

        return $expense;
    }
}
