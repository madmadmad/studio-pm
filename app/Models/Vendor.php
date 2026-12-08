<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Someone the studio pays. The ones marked `is_1099` get a 1099 from the
// CPA when what they were paid by check or ACH in a year reaches the
// threshold (see Vendors1099Report). Their W-9 is kept as its PDF on the
// private disk; the tax ID itself is never typed in.
class Vendor extends Model
{
    public const FORMS = ['nec' => '1099-NEC', 'misc' => '1099-MISC'];

    protected $fillable = ['name', 'legal_name', 'email', 'address', 'is_1099', 'form_1099', 'notes'];

    protected $hidden = ['w9_path'];

    protected $appends = ['has_w9'];

    protected $casts = [
        'is_1099' => 'boolean',
        'w9_received_at' => 'datetime',
    ];

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function getHasW9Attribute(): bool
    {
        return (bool) $this->w9_path;
    }

    // The vendor an expense with this name is from: the same name, any case.
    public static function forName(?string $name): ?self
    {
        $name = mb_strtolower(trim((string) $name));

        return $name === '' ? null : static::whereRaw('lower(trim(name)) = ?', [$name])->first();
    }

    // Links this vendor's past expenses -- the ones with its name and no
    // vendor yet. Returns how many.
    public function linkExpensesByName(): int
    {
        return Expense::whereNull('vendor_id')
            ->whereRaw('lower(trim(name)) = ?', [mb_strtolower(trim($this->name))])
            ->update(['vendor_id' => $this->id]);
    }

    // What a year's payments to a vendor must reach for a 1099. $600
    // through 2025; $2,000 for payments made from 2026 on (the 2025 tax
    // law; confirmed by Bill, Dec 2026). It's to be indexed for inflation
    // after 2026, so check the figure with the CPA from 2027 on.
    public static function threshold(int $year): int
    {
        return $year >= 2026 ? 2000 : 600;
    }
}
