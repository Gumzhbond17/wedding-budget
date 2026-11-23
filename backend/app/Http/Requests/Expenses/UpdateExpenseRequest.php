<?php

namespace App\Http\Requests\Expenses;

use App\Actions\Expenses\ManageExpense;
use App\Enums\Currency;
use App\Enums\ExpenseStatus;
use App\Rules\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExpenseRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'category_id' => ['sometimes', 'integer'],
            'description' => ['sometimes', 'required', 'string', 'max:255'],
            'vendor_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'currency' => ['sometimes', Rule::enum(Currency::class)],
            'estimated_amount' => ['sometimes', new Money],
            'actual_amount' => ['sometimes', 'nullable', $this->filled('paid_date') ? Money::positive() : new Money],
            'status' => ['sometimes', Rule::in(array_column(ExpenseStatus::userSettable(), 'value'))],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            // Keeps the expense's single payment at actual_amount on this date (ManageExpense).
            'paid_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:today'],
            // Only stored together with paid_date, on the single quick-entry payment.
            'payer_id' => ['exclude_without:paid_date', 'sometimes', 'nullable', 'integer'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ManageExpense::messages();
    }
}
