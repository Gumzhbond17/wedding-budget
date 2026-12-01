<?php

namespace App\Models;

use Database\Factories\GuestGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who gave a gift envelope (e.g. the groom's family, colleagues), managed per wedding in
 * Settings. Envelopes reference it by id, so a rename keeps every envelope and report line.
 */
#[Fillable(['name'])]
class GuestGroup extends Model
{
    /** @use HasFactory<GuestGroupFactory> */
    use HasFactory;

    /**
     * Group names copied into every new wedding, in display order. Kept in English and
     * translated by the frontend while unrenamed, like the default category names.
     *
     * @var list<string>
     */
    public const array DEFAULT_NAMES = [
        "Groom's family",
        "Bride's family",
        'Relatives',
        'Friends',
        'Colleagues',
        'Neighbors',
        'Other',
    ];

    /**
     * @return BelongsTo<Wedding, $this>
     */
    public function wedding(): BelongsTo
    {
        return $this->belongsTo(Wedding::class);
    }

    /**
     * @return HasMany<GiftEnvelope, $this>
     */
    public function giftEnvelopes(): HasMany
    {
        return $this->hasMany(GiftEnvelope::class);
    }
}
