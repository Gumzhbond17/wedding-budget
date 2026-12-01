<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsMoney;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wraps the array from FinancialReportService::build(). Every amount is in the wedding's base
 * currency and carries it.
 *
 * @property array<string, mixed> $resource
 */
class ReportResource extends JsonResource
{
    use FormatsMoney;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $base = $this->resource['base_currency'];
        $money = fn (string $amount): array => $this->money($amount, $base);
        $rows = fn (array $rows): array => array_map(fn (array $row): array => [...$row, 'amount' => $money($row['amount'])], $rows);

        return [
            'period' => $this->resource['period'],
            'base_currency' => $base->value,
            'totals' => array_map($money, $this->resource['totals']),
            'revenue_by_category' => $rows($this->resource['revenue_by_category']),
            'gift_envelopes_by_group' => $rows($this->resource['gift_envelopes_by_group']),
            'gift_envelopes_by_side' => $rows($this->resource['gift_envelopes_by_side']),
            'expenses_by_category' => $rows($this->resource['expenses_by_category']),
            'expenses_by_payer' => $rows($this->resource['expenses_by_payer']),
        ];
    }
}
