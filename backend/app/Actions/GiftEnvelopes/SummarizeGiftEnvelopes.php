<?php

namespace App\Actions\GiftEnvelopes;

use App\Enums\WeddingSide;
use App\Models\Wedding;
use BcMath\Number;
use Illuminate\Support\Collection;

/**
 * Envelope count and total per guest group and per side for the whole wedding (list filters
 * do not apply), in one GROUP BY on (group, side) folded both ways in PHP, plus the wedding's
 * groups (one query) so every group is listed, with zeros when unused, in Settings order.
 *
 * Counts include drafts (they are cards in hand); totals do not, like every other total.
 * Envelopes with no group yet are summed apart as `ungrouped`; with no side, as `sides.none`.
 */
final class SummarizeGiftEnvelopes
{
    /**
     * @return array{
     *     count: int,
     *     drafts: int,
     *     total: string,
     *     groups: list<array{id: int, name: string, count: int, total: string}>,
     *     ungrouped: array{count: int, total: string},
     *     sides: array{groom: array{count: int, total: string}, bride: array{count: int, total: string}, none: array{count: int, total: string}},
     * }
     */
    public function handle(Wedding $wedding): array
    {
        $rows = $wedding->giftEnvelopes()->toBase()
            ->select('guest_group_id', 'side')
            ->selectRaw('COUNT(*) AS envelopes')
            ->selectRaw('SUM(amount IS NULL OR received_date IS NULL) AS drafts')
            // Same rule as GiftEnvelope::counted(): a draft adds nothing.
            ->selectRaw('SUM(CASE WHEN received_date IS NOT NULL THEN amount END) AS total')
            ->groupBy('guest_group_id', 'side')
            ->get();

        $byGroup = $this->fold($rows, 'guest_group_id');
        $bySide = $this->fold($rows, 'side');

        $groups = [];
        foreach ($wedding->guestGroups()->orderBy('id')->get(['id', 'name']) as $group) {
            $groups[] = ['id' => $group->id, 'name' => $group->name, ...$this->figures($byGroup, (string) $group->id)];
        }

        $sides = [];
        foreach (WeddingSide::cases() as $side) {
            $sides[$side->value] = $this->figures($bySide, $side->value);
        }
        $sides[GiftEnvelopeListCriteria::SIDE_NONE] = $this->figures($bySide, '');

        $all = $this->fold($rows, null)->get('');

        return [
            'count' => $all['count'] ?? 0,
            'drafts' => $all['drafts'] ?? 0,
            'total' => (string) ($all['total'] ?? new Number('0.00')),
            'groups' => $groups,
            'ungrouped' => $this->figures($byGroup, ''),
            'sides' => $sides,
        ];
    }

    /**
     * Adds up the (group, side) rows per value of one column; null column = one bucket for all.
     * A null value (no group, no side) is keyed ''.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<string, array{count: int, drafts: int, total: Number}>
     */
    private function fold(Collection $rows, ?string $column): Collection
    {
        return $rows
            ->groupBy(fn (object $row): string => $column === null ? '' : (string) $row->{$column})
            ->map(fn (Collection $rows): array => [
                'count' => (int) $rows->sum('envelopes'),
                'drafts' => (int) $rows->sum('drafts'),
                'total' => $rows->reduce(fn (Number $sum, object $row): Number => $sum + new Number($row->total ?? '0.00'), new Number('0.00')),
            ]);
    }

    /**
     * @param  Collection<string, array{count: int, drafts: int, total: Number}>  $folded
     * @return array{count: int, total: string}
     */
    private function figures(Collection $folded, string $key): array
    {
        $figures = $folded->get($key);

        return ['count' => $figures['count'] ?? 0, 'total' => (string) ($figures['total'] ?? new Number('0.00'))];
    }
}
