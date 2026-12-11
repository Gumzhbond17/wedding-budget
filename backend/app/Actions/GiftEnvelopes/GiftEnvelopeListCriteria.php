<?php

namespace App\Actions\GiftEnvelopes;

/**
 * Validated filters, sort and page size for the gift envelope list, built by
 * ListGiftEnvelopesRequest::criteria() from whitelisted input only.
 */
final readonly class GiftEnvelopeListCriteria
{
    /** Side filter value for envelopes whose side is not specified (null side). */
    public const string SIDE_NONE = 'none';

    /** Group filter value for envelopes with no guest group yet (null guest_group_id). */
    public const string GROUP_NONE = 'none';

    /**
     * @param  'asc'|'desc'  $sortDirection
     */
    public function __construct(
        public ?string $search,
        /** A guest group id, GROUP_NONE, or null for any group. */
        public int|string|null $guestGroupId,
        /** A WeddingSide value, SIDE_NONE, or null for any side. */
        public ?string $side,
        /** true: drafts only, false: complete envelopes only, null: both. */
        public ?bool $draft,
        public ?string $dateFrom,
        public ?string $dateTo,
        public string $sortColumn,
        public string $sortDirection,
        public int $perPage,
    ) {}
}
