<?php

namespace App\Actions\GiftEnvelopes;

use App\Models\GiftEnvelope;
use App\Models\Wedding;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Paginated gift envelope list of one wedding. Search matches any part of the full name,
 * so "Bounmy" finds "Mr Bounmy Sengdara"; LIKE wildcards in the input are matched literally.
 */
final class ListGiftEnvelopes
{
    /**
     * @return LengthAwarePaginator<int, GiftEnvelope>
     */
    public function handle(Wedding $wedding, GiftEnvelopeListCriteria $criteria): LengthAwarePaginator
    {
        return $wedding->giftEnvelopes()
            ->matching($criteria->search, $criteria->dateFrom, $criteria->dateTo)
            ->with('guestGroup')
            ->when($criteria->guestGroupId, fn ($query, int|string $groupId) => $groupId === GiftEnvelopeListCriteria::GROUP_NONE
                ? $query->whereNull('guest_group_id')
                : $query->where('guest_group_id', $groupId))
            ->when($criteria->side, fn ($query, string $side) => $side === GiftEnvelopeListCriteria::SIDE_NONE
                ? $query->whereNull('side')
                : $query->where('side', $side))
            ->when($criteria->draft !== null, fn ($query) => $criteria->draft ? $query->drafts() : $query->counted())
            ->orderBy($criteria->sortColumn, $criteria->sortDirection)
            // Tie-breaker: equal sort values would otherwise shuffle rows between pages.
            ->orderBy('id', $criteria->sortDirection)
            ->paginate($criteria->perPage)
            ->withQueryString();
    }
}
