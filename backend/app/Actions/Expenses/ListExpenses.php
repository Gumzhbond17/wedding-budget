<?php

namespace App\Actions\Expenses;

use App\Actions\RecordListCriteria;
use App\Models\Expense;
use App\Models\Wedding;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Paginated expense list of one wedding. Expenses are reported by what was actually paid
 * (decided 2026-11-23): each row carries last_paid_date (its latest payment), and the date
 * range keeps expenses with at least one payment inside it; payer_id keeps those with a payment
 * made by that payer.
 */
final class ListExpenses
{
    /**
     * @return LengthAwarePaginator<int, Expense>
     */
    public function handle(Wedding $wedding, RecordListCriteria $criteria, ?int $payerId = null): LengthAwarePaginator
    {
        return $wedding->expenses()
            // Payments (few per expense) carry the receipt metadata the list shows and attaches.
            ->with(['category', 'payments' => fn ($payments) => $payments->with(['payer', 'receipts'])->orderBy('paid_date')->orderBy('id')])
            ->withMax('payments as last_paid_date', 'paid_date')
            ->when($criteria->categoryId, fn ($query, int $id) => $query->where('category_id', $id))
            ->when($criteria->status, fn ($query, string $status) => $query->where('status', $status))
            ->when($criteria->currency, fn ($query, string $currency) => $query->where('currency', $currency))
            ->when($criteria->dateFrom || $criteria->dateTo, fn ($query) => $query->whereHas('payments', fn ($payments) => $payments
                ->when($criteria->dateFrom, fn ($payments, string $from) => $payments->where('paid_date', '>=', $from))
                ->when($criteria->dateTo, fn ($payments, string $to) => $payments->where('paid_date', '<=', $to))))
            ->when($payerId, fn ($query, int $id) => $query->whereHas('payments', fn ($payments) => $payments->where('payer_id', $id)))
            ->orderBy($criteria->sortColumn, $criteria->sortDirection)
            // Tie-breaker: equal sort values would otherwise shuffle rows between pages.
            ->orderBy('id', $criteria->sortDirection)
            ->paginate($criteria->perPage)
            ->withQueryString();
    }
}
