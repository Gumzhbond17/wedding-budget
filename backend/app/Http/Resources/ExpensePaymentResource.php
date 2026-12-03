<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsMoney;
use App\Models\ExpensePayment;
use App\Models\ExpensePaymentReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ExpensePayment
 */
class ExpensePaymentResource extends JsonResource
{
    use FormatsMoney;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'expense_id' => $this->expense_id,
            'amount' => $this->money($this->amount, $this->currency),
            'exchange_rate' => $this->exchange_rate,
            'base_amount' => $this->money($this->base_amount, $this->expense->wedding->base_currency),
            'paid_date' => $this->paid_date->toDateString(),
            'payment_method' => $this->payment_method,
            'payer_id' => $this->payer_id,
            // Loaded by every endpoint that returns payments (lists, expense, payment writes).
            'payer' => $this->whenLoaded('payer', fn (): ?array => $this->payer === null ? null : [
                'id' => $this->payer->id,
                'name' => $this->payer->name,
            ]),
            'notes' => $this->notes,
            // Metadata only, in upload order. A file is reachable solely through a short-lived
            // signed URL from GET .../payments/{payment}/receipts/{receipt}, never a storage path.
            'receipts' => $this->whenLoaded('receipts', fn (): array => $this->receipts->map(fn (ExpensePaymentReceipt $receipt): array => [
                'id' => $receipt->id,
                'original_name' => $receipt->original_name,
                'mime_type' => $receipt->mime_type,
                'size' => $receipt->size,
            ])->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
