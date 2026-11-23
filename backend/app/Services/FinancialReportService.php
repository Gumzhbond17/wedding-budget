<?php

namespace App\Services;

use App\Enums\CategoryType;
use App\Enums\Currency;
use App\Enums\RevenueStatus;
use App\Models\Wedding;
use BcMath\Number;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Revenue and expense report of actual money over a period (docs/business-rules.md):
 * - revenue = received revenues by received_date, per category, plus gift envelopes by
 *   received_date, per guest group (expected revenue is left out);
 * - expenses = payments by paid_date, per expense category and per payer (the wedding's payer
 *   list in Settings, grouped by id; payments without a payer are one "not specified" row).
 *
 * Every figure is a SQL SUM of stored base-currency snapshots (never re-converted), so the
 * sections add up to the totals. Soft-deleted revenues, envelopes and expenses (with their
 * payments) are excluded. A fixed QUERY_COUNT queries whatever the number of records.
 */
final class FinancialReportService
{
    public const int QUERY_COUNT = 4;

    /**
     * @param  ?string  $from  first day included (Y-m-d), or null for no lower bound
     * @param  ?string  $to  last day included (Y-m-d), or null for no upper bound
     * @return array{
     *     period: array{from: ?string, to: ?string},
     *     base_currency: Currency,
     *     totals: array{revenue_received: string, gift_envelopes: string, expenses_paid: string, net: string},
     *     revenue_by_category: list<array{id: int, name: string, amount: string, count: int, share_percent: string}>,
     *     gift_envelopes_by_group: list<array{group: string, amount: string, count: int, share_percent: string}>,
     *     expenses_by_category: list<array{id: int, name: string, amount: string, count: int, share_percent: string}>,
     *     expenses_by_payer: list<array{id: ?int, name: ?string, amount: string, count: int, share_percent: string}>,
     * }
     */
    public function build(Wedding $wedding, ?string $from, ?string $to): array
    {
        $revenue = $this->revenueByCategory($wedding, $from, $to);
        $envelopes = $this->envelopesByGroup($wedding, $from, $to);
        $byCategory = $this->expensesByCategory($wedding, $from, $to);
        $byPayer = $this->expensesByPayer($wedding, $from, $to);

        $revenueTotal = $this->sum($revenue);
        $envelopeTotal = $this->sum($envelopes);
        $received = $revenueTotal + $envelopeTotal;
        $paid = $this->sum($byPayer);

        return [
            'period' => ['from' => $from, 'to' => $to],
            'base_currency' => $wedding->base_currency,
            'totals' => [
                // Envelopes are received money too (as on the dashboard).
                'revenue_received' => (string) $received,
                'gift_envelopes' => (string) $envelopeTotal,
                'expenses_paid' => (string) $paid,
                'net' => (string) ($received - $paid),
            ],
            'revenue_by_category' => $this->rows($revenue, $received, fn (object $row): array => ['id' => (int) $row->id, 'name' => $row->name]),
            'gift_envelopes_by_group' => $this->rows($envelopes, $received, fn (object $row): array => ['group' => $row->guest_group]),
            'expenses_by_category' => $this->rows($byCategory, $paid, fn (object $row): array => ['id' => (int) $row->id, 'name' => $row->name]),
            'expenses_by_payer' => $this->rows($byPayer, $paid, fn (object $row): array => ['id' => $row->id === null ? null : (int) $row->id, 'name' => $row->name]),
        ];
    }

    /**
     * @return Collection<int, object>
     */
    private function revenueByCategory(Wedding $wedding, ?string $from, ?string $to): Collection
    {
        return DB::table('revenues AS r')
            ->join('categories AS c', fn ($join) => $join->on('c.id', '=', 'r.category_id')->on('c.wedding_id', '=', 'r.wedding_id'))
            ->where('r.wedding_id', $wedding->getKey())
            ->where('c.type', CategoryType::Revenue->value)
            ->where('r.status', RevenueStatus::Received->value)
            ->whereNull('r.deleted_at')
            ->when($from, fn ($query, string $date) => $query->where('r.received_date', '>=', $date))
            ->when($to, fn ($query, string $date) => $query->where('r.received_date', '<=', $date))
            ->select('c.id', 'c.name')
            ->selectRaw('SUM(r.base_amount) AS amount, COUNT(*) AS count')
            ->groupBy('c.id', 'c.name')
            ->get();
    }

    /**
     * Envelope amounts are already in the base currency.
     *
     * @return Collection<int, object>
     */
    private function envelopesByGroup(Wedding $wedding, ?string $from, ?string $to): Collection
    {
        return $wedding->giftEnvelopes()->toBase()
            ->when($from, fn ($query, string $date) => $query->where('received_date', '>=', $date))
            ->when($to, fn ($query, string $date) => $query->where('received_date', '<=', $date))
            ->select('guest_group')
            ->selectRaw('SUM(amount) AS amount, COUNT(*) AS count')
            ->groupBy('guest_group')
            ->get();
    }

    /**
     * @return Collection<int, object>
     */
    private function expensesByCategory(Wedding $wedding, ?string $from, ?string $to): Collection
    {
        return $this->payments($wedding, $from, $to)
            ->join('categories AS c', fn ($join) => $join->on('c.id', '=', 'e.category_id')->on('c.wedding_id', '=', 'e.wedding_id'))
            ->select('c.id', 'c.name')
            ->selectRaw('SUM(p.base_amount) AS amount, COUNT(*) AS count')
            ->groupBy('c.id', 'c.name')
            ->get();
    }

    /**
     * @return Collection<int, object>
     */
    private function expensesByPayer(Wedding $wedding, ?string $from, ?string $to): Collection
    {
        // Grouped by id, not name: renaming a payer in Settings keeps its history together.
        return $this->payments($wedding, $from, $to)
            ->leftJoin('payers AS y', 'y.id', '=', 'p.payer_id')
            ->select('y.id', 'y.name')
            ->selectRaw('SUM(p.base_amount) AS amount, COUNT(*) AS count')
            ->groupBy('y.id', 'y.name')
            ->get();
    }

    /**
     * Payments in the period, of the wedding's expenses that are not soft-deleted.
     */
    private function payments(Wedding $wedding, ?string $from, ?string $to): Builder
    {
        return DB::table('expense_payments AS p')
            ->join('expenses AS e', 'e.id', '=', 'p.expense_id')
            ->where('e.wedding_id', $wedding->getKey())
            ->whereNull('e.deleted_at')
            ->when($from, fn ($query, string $date) => $query->where('p.paid_date', '>=', $date))
            ->when($to, fn ($query, string $date) => $query->where('p.paid_date', '<=', $date));
    }

    /**
     * Rows with their share of the section total, largest first (ties by label). Shares are
     * rounded per row to 2 decimals, so they may add up to 99.99–100.01.
     *
     * @param  Collection<int, object>  $rows
     * @param  Closure(object): array<string, mixed>  $label
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $rows, Number $total, Closure $label): array
    {
        $result = $rows->map(function (object $row) use ($total, $label): array {
            $amount = new Number($row->amount ?? '0.00');

            return [
                ...$label($row),
                'amount' => (string) $amount,
                'count' => (int) $row->count,
                'share_percent' => $total == 0 ? '0.00' : (string) ($amount * 100 / $total)->round(2),
            ];
        })->all();

        usort($result, fn (array $a, array $b): int => bccomp($b['amount'], $a['amount'], 2)
            ?: strcmp((string) ($a['name'] ?? $a['group'] ?? ''), (string) ($b['name'] ?? $b['group'] ?? '')));

        return $result;
    }

    /**
     * @param  Collection<int, object>  $rows
     */
    private function sum(Collection $rows): Number
    {
        return $rows->reduce(fn (Number $total, object $row): Number => $total + new Number($row->amount ?? '0.00'), new Number('0.00'));
    }
}
