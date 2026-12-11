<?php

namespace App\Models;

use App\Enums\WeddingSide;
use Database\Factories\GiftEnvelopeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Money one guest gave in an invitation card envelope, in the wedding's base currency.
 * Counted as received revenue on the dashboard (docs/business-rules.md, "Gift envelopes"),
 * except drafts, which miss the amount or the date.
 */
#[Fillable(['full_name', 'amount', 'guest_group_id', 'side', 'received_date', 'notes'])]
class GiftEnvelope extends Model
{
    /** @use HasFactory<GiftEnvelopeFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'side' => WeddingSide::class,
            'received_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Wedding, $this>
     */
    public function wedding(): BelongsTo
    {
        return $this->belongsTo(Wedding::class);
    }

    /**
     * Who gave it, from the wedding's guest groups (Settings); null while not chosen.
     * guest_group_id is fillable because the Form Requests restrict it to this wedding's groups.
     *
     * @return BelongsTo<GuestGroup, $this>
     */
    public function guestGroup(): BelongsTo
    {
        return $this->belongsTo(GuestGroup::class);
    }

    /**
     * A draft was saved with only some details (typically just the name). Without an amount
     * there is nothing to add; without a date it cannot be placed in the monthly cash flow,
     * and counting it in totals but not the cash flow would make the two disagree.
     */
    public function isDraft(): bool
    {
        return $this->amount === null || $this->received_date === null;
    }

    /**
     * Envelopes that count as received revenue: not drafts. A missing guest group does not
     * stop an envelope from counting; it is reported as "not specified".
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function counted(Builder $query): void
    {
        $query->whereNotNull('amount')->whereNotNull('received_date');
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function drafts(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('amount')->orWhereNull('received_date'));
    }

    /**
     * Search and date filters, shared by the list and its summary so their counts always agree.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function matching(Builder $query, ?string $search, ?string $dateFrom, ?string $dateTo): void
    {
        $query
            // MySQL's default LIKE escape character is the backslash.
            ->when($search, fn (Builder $query, string $search) => $query->whereLike(
                'full_name',
                '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%',
            ))
            ->when($dateFrom, fn (Builder $query, string $from) => $query->where('received_date', '>=', $from))
            ->when($dateTo, fn (Builder $query, string $to) => $query->where('received_date', '<=', $to));
    }
}
