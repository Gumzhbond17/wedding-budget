<?php

namespace App\Http\Requests\GiftEnvelopes;

use App\Enums\WeddingSide;
use App\Rules\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Partial update; a field that is sent must still be valid on its own.
 */
class UpdateGiftEnvelopeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Saving an envelope with its own unchanged name is not a duplicate.
            'full_name' => ['sometimes', 'required', 'string', 'max:150', StoreGiftEnvelopeRequest::uniqueNameInWedding($this->route('wedding'))->ignore($this->route('giftEnvelope'))],
            // Null empties the field again (the envelope becomes a draft if amount or date).
            'amount' => ['sometimes', 'nullable', Money::positive()],
            'guest_group_id' => ['sometimes', 'nullable', 'integer', StoreGiftEnvelopeRequest::groupOfWedding($this->route('wedding'))],
            'side' => ['sometimes', 'nullable', Rule::enum(WeddingSide::class)],
            'received_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Same name normalisation as on create, so a duplicate cannot slip in through an edit.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('full_name'))) {
            $this->merge(['full_name' => Str::squish($this->input('full_name'))]);
        }
    }
}
