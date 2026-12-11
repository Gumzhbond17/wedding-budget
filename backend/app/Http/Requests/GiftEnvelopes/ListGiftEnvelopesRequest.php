<?php

namespace App\Http\Requests\GiftEnvelopes;

use App\Actions\GiftEnvelopes\GiftEnvelopeListCriteria;
use App\Enums\WeddingSide;
use App\Http\Requests\ListRecordsRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ?search=&guest_group_id=&side=groom&draft=1&date_from=&date_to=&sort=-received_date&per_page=25
 *
 * side is groom, bride, or none for envelopes whose side is not specified yet;
 * guest_group_id is an id, or none for envelopes with no group yet.
 *
 * draft=1 lists only drafts (no amount or no date), draft=0 only complete envelopes.
 *
 * Sort keys are whitelisted, so user input never reaches ORDER BY unchecked.
 */
class ListGiftEnvelopesRequest extends FormRequest
{
    /** @var list<string> */
    private const array SORTABLE = ['full_name', 'amount', 'received_date', 'created_at'];

    /** Oldest first (decided 2026-11-30): envelopes in the order they were entered; shared with the export. */
    public const string DEFAULT_SORT = 'created_at';

    /**
     * Accepted sort values: each sortable column, ascending or with "-" for descending.
     *
     * @return list<string>
     */
    public static function sorts(): array
    {
        return collect(self::SORTABLE)->flatMap(fn (string $column): array => [$column, "-{$column}"])->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $sorts = self::sorts();

        return [
            'search' => ['sometimes', 'string', 'max:150'],
            // Any integer: an id of another wedding simply matches nothing in this wedding's list.
            'guest_group_id' => ['sometimes', Rule::when($this->input('guest_group_id') !== GiftEnvelopeListCriteria::GROUP_NONE, ['integer'])],
            'side' => ['sometimes', Rule::in([...array_column(WeddingSide::cases(), 'value'), GiftEnvelopeListCriteria::SIDE_NONE])],
            'draft' => ['sometimes', 'boolean'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'sort' => ['sometimes', Rule::in($sorts)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.ListRecordsRequest::MAX_PER_PAGE],
        ];
    }

    public function criteria(string $defaultSort): GiftEnvelopeListCriteria
    {
        $sort = $this->validated('sort', $defaultSort);
        $group = $this->validated('guest_group_id');
        $search = trim((string) $this->validated('search', ''));

        return new GiftEnvelopeListCriteria(
            search: $search === '' ? null : $search,
            guestGroupId: $group === null || $group === GiftEnvelopeListCriteria::GROUP_NONE ? $group : (int) $group,
            side: $this->validated('side'),
            draft: $this->validated('draft') === null ? null : $this->boolean('draft'),
            dateFrom: $this->validated('date_from'),
            dateTo: $this->validated('date_to'),
            sortColumn: ltrim($sort, '-'),
            sortDirection: str_starts_with($sort, '-') ? 'desc' : 'asc',
            perPage: (int) $this->validated('per_page', ListRecordsRequest::DEFAULT_PER_PAGE),
        );
    }
}
