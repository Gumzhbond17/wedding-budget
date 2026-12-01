<?php

namespace App\Http\Requests\GiftEnvelopes;

use App\Enums\WeddingSide;
use App\Models\Wedding;
use App\Rules\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * No currency field: an envelope is always in the wedding's base currency.
 *
 * Only the name is required: a card can be saved as a draft and its amount, group, side and date
 * filled in later. A typed amount must still be above zero; "unknown" is an empty amount.
 */
class StoreGiftEnvelopeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:150', self::uniqueNameInWedding($this->route('wedding'))],
            'amount' => ['nullable', Money::positive()],
            'guest_group_id' => ['nullable', 'integer', self::groupOfWedding($this->route('wedding'))],
            'side' => ['nullable', Rule::enum(WeddingSide::class)],
            'received_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Squish the name first so "Noy  Keo" and " Noy Keo " count as the same guest as
     * "Noy Keo", and are stored that way.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('full_name'))) {
            $this->merge(['full_name' => Str::squish($this->input('full_name'))]);
        }
    }

    /**
     * One envelope per full name in a wedding, so the same card is not typed twice. Only
     * live envelopes count: a deleted one can be typed again. The column's case-insensitive
     * collation makes "noy keo" match "Noy Keo".
     */
    public static function uniqueNameInWedding(Wedding $wedding): Unique
    {
        return Rule::unique('gift_envelopes', 'full_name')
            ->where('wedding_id', $wedding->getKey())
            ->withoutTrashed();
    }

    /**
     * Only a group of this wedding: an id from another wedding is refused as if it did not
     * exist (no IDOR, and nothing revealed about other weddings).
     */
    public static function groupOfWedding(Wedding $wedding): Exists
    {
        return Rule::exists('guest_groups', 'id')->where('wedding_id', $wedding->getKey());
    }
}
