<?php

namespace App\Http\Requests\Payers;

use App\Models\Payer;
use App\Models\Wedding;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create and rename a payer: a name unique within the wedding (trimmed by the TrimStrings
 * middleware, compared case-insensitively by the column collation).
 */
class PayerRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Wedding $wedding */
        $wedding = $this->route('wedding');
        /** @var ?Payer $payer */
        $payer = $this->route('payer');

        return [
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('payers')->where('wedding_id', $wedding->getKey())->ignore($payer?->getKey()),
            ],
        ];
    }
}
