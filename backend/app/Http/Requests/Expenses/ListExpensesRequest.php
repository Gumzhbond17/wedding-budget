<?php

namespace App\Http\Requests\Expenses;

use App\Enums\ExpenseStatus;
use App\Http\Requests\ListRecordsRequest;

class ListExpensesRequest extends ListRecordsRequest
{
    protected function sortable(): array
    {
        // last_paid_date is the aggregate selected by ListExpenses.
        return ['base_estimated_amount', 'base_actual_amount', 'base_paid_amount', 'last_paid_date', 'due_date', 'created_at'];
    }

    protected function statuses(): array
    {
        return array_column(ExpenseStatus::cases(), 'value');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'payer_id' => ['sometimes', 'integer']];
    }

    /**
     * ?payer_id= filter. A foreign id simply matches nothing: the query is scoped to the wedding.
     */
    public function payerId(): ?int
    {
        $payerId = $this->validated('payer_id');

        return $payerId === null ? null : (int) $payerId;
    }
}
