<?php

namespace App\Http\Requests\GuestGroups;

use App\Models\GuestGroup;
use App\Models\Wedding;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create and rename a guest group: a name unique within the wedding (trimmed by the
 * TrimStrings middleware, compared case-insensitively by the column collation).
 */
class GuestGroupRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Wedding $wedding */
        $wedding = $this->route('wedding');
        /** @var ?GuestGroup $group */
        $group = $this->route('guestGroup');

        return [
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('guest_groups')->where('wedding_id', $wedding->getKey())->ignore($group?->getKey()),
            ],
        ];
    }
}
