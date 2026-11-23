<?php

namespace App\Models;

use Database\Factories\PayerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person or party who pays expenses (e.g. the groom, the bride's mother), managed per
 * wedding in Settings. Payments reference it by id, so the report groups by payer without
 * spellings splitting one person into several rows. Not a user account.
 */
#[Fillable(['name'])]
class Payer extends Model
{
    /** @use HasFactory<PayerFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Wedding, $this>
     */
    public function wedding(): BelongsTo
    {
        return $this->belongsTo(Wedding::class);
    }

    /**
     * @return HasMany<ExpensePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(ExpensePayment::class);
    }
}
