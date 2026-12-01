<?php

namespace App\Actions\GuestGroups;

use App\Models\GuestGroup;
use App\Models\Wedding;
use Illuminate\Database\Eloquent\Collection;

/**
 * A wedding's guest groups in creation order (the seeded defaults keep their order: families
 * first), with how many envelopes each has. Not paginated: a wedding has a handful of groups.
 */
final class ListGuestGroups
{
    /**
     * @return Collection<int, GuestGroup>
     */
    public function handle(Wedding $wedding): Collection
    {
        // Trashed envelopes counted too: they still block a delete (RESTRICT foreign key).
        return $wedding->guestGroups()
            ->withCount(['giftEnvelopes' => fn ($query) => $query->withTrashed()])
            ->orderBy('id')
            ->get();
    }
}
