<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsMoney;
use App\Models\GiftEnvelope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin GiftEnvelope
 */
class GiftEnvelopeResource extends JsonResource
{
    use FormatsMoney;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            // Always the wedding's base currency; null while not entered yet.
            'amount' => $this->amount === null ? null : $this->money($this->amount, $this->wedding->base_currency),
            'guest_group_id' => $this->guest_group_id,
            // Name included so the list needs no second lookup; null while no group is chosen.
            'guest_group' => $this->whenLoaded('guestGroup', fn (): ?array => $this->guestGroup === null
                ? null
                : ['id' => $this->guestGroup->id, 'name' => $this->guestGroup->name]),
            // 'groom' or 'bride'; null while not specified.
            'side' => $this->side?->value,
            'received_date' => $this->received_date?->toDateString(),
            // No amount or no date: counted nowhere until completed.
            'is_draft' => $this->isDraft(),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
