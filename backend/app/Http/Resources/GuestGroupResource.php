<?php

namespace App\Http\Resources;

use App\Models\GuestGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin GuestGroup
 */
class GuestGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            // On the list only: Settings shows it and explains why delete is refused.
            'envelopes_count' => $this->whenCounted('giftEnvelopes'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
