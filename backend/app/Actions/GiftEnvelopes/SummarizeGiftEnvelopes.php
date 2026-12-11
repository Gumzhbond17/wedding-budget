<?php

namespace App\Actions\GiftEnvelopes;

use App\Enums\WeddingSide;
use App\Models\Wedding;
use BcMath\Number;
use Illuminate\Support\Collection;

/**
 * Envelope counts and totals for the list page: the whole wedding, the filtered list, and a
 * breakdown per guest group, per side and for drafts.
 *
 * The breakdowns are facets: each follows every filter except its own. With side=bride the
 * groups count bride envelopes only, while the sides keep both figures so the user can switch.
 * The count on a line is therefore always the number of rows that choosing it lists.
 *
 * Counts include drafts (they are cards in hand); totals do not, like every other total.
 * Envelopes with no group yet are summed apart as `ungrouped`; with no side, as `sides.none`.
 */
final class SummarizeGiftEnvelopes
{
    /** Same rule as GiftEnvelope::counted(): a draft adds nothing. */
    private const string TOTAL = 'SUM(CASE WHEN received_date IS NOT NULL THEN amount END) AS total';

    /**
     * @return array{
     *     count: int,
     *     total: string,
     *     filtered: array{count: int, total: string},
     *     drafts: int,
     *     groups: list<array{id: int, name: string, count: int, total: string}>,
     *     ungrouped: array{count: int, total: string},
     *     sides: array{groom: array{count: int, total: string}, bride: array{count: int, total: string}, none: array{count: int, total: string}},
     * }
     */
    public function handle(Wedding $wedding, GiftEnvelopeListCriteria $criteria): array
    {
        $all = $wedding->giftEnvelopes()->toBase()
            ->selectRaw('COUNT(*) AS envelopes')
            ->selectRaw(self::TOTAL)
            ->first();

        // Search and dates apply to every figure, so SQL filters them. Group, side and draft
        // are applied in PHP, because each breakdown leaves a different one of them out.
        $rows = $wedding->giftEnvelopes()
            ->matching($criteria->search, $criteria->dateFrom, $criteria->dateTo)
            ->toBase()
            ->select('guest_group_id', 'side')
            ->selectRaw('(amount IS NULL OR received_date IS NULL) AS is_draft')
            ->selectRaw('COUNT(*) AS envelopes')
            ->selectRaw(self::TOTAL)
            ->groupBy('guest_group_id', 'side', 'is_draft')
            ->get();

        $inGroup = fn (object $row): bool => $criteria->guestGroupId === null
            || ($criteria->guestGroupId === GiftEnvelopeListCriteria::GROUP_NONE
                ? $row->guest_group_id === null
                : (int) $row->guest_group_id === $criteria->guestGroupId);
        $onSide = fn (object $row): bool => $criteria->side === null
            || ($row->side ?? GiftEnvelopeListCriteria::SIDE_NONE) === $criteria->side;
        $draftMatches = fn (object $row): bool => $criteria->draft === null || (bool) $row->is_draft === $criteria->draft;

        $byGroup = $rows->filter($onSide)->filter($draftMatches)->groupBy(fn (object $row): string => (string) $row->guest_group_id);
        $bySide = $rows->filter($inGroup)->filter($draftMatches)->groupBy(fn (object $row): string => (string) $row->side);

        // Every group is listed, with zeros when unused, in Settings order.
        $groups = [];
        foreach ($wedding->guestGroups()->orderBy('id')->get(['id', 'name']) as $group) {
            $groups[] = ['id' => $group->id, 'name' => $group->name, ...$this->figures($byGroup->get((string) $group->id))];
        }

        $sides = [];
        foreach (WeddingSide::cases() as $side) {
            $sides[$side->value] = $this->figures($bySide->get($side->value));
        }
        // A null group or side is keyed ''.
        $sides[GiftEnvelopeListCriteria::SIDE_NONE] = $this->figures($bySide->get(''));

        return [
            ...$this->figures(collect([$all])),
            'filtered' => $this->figures($rows->filter($inGroup)->filter($onSide)->filter($draftMatches)),
            'drafts' => $this->figures($rows->filter($inGroup)->filter($onSide)->where('is_draft', 1))['count'],
            'groups' => $groups,
            'ungrouped' => $this->figures($byGroup->get('')),
            'sides' => $sides,
        ];
    }

    /**
     * Adds up aggregate rows; null (no row for that group or side) gives zeros.
     *
     * @param  Collection<int, object>|null  $rows
     * @return array{count: int, total: string}
     */
    private function figures(?Collection $rows): array
    {
        $rows ??= collect();

        return [
            'count' => (int) $rows->sum('envelopes'),
            'total' => (string) $rows->reduce(fn (Number $sum, object $row): Number => $sum + new Number($row->total ?? '0.00'), new Number('0.00')),
        ];
    }
}
