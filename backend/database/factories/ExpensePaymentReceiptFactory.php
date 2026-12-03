<?php

namespace Database\Factories;

use App\Models\ExpensePayment;
use App\Models\ExpensePaymentReceipt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Receipt rows only: no file is written. Tests that stream a receipt put the file on a faked
 * "receipts" disk at the row's path themselves.
 *
 * @extends Factory<ExpensePaymentReceipt>
 */
class ExpensePaymentReceiptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'expense_payment_id' => ExpensePayment::factory(),
            'path' => fn (array $attributes) => "payments/{$attributes['expense_payment_id']}/".Str::random(40).'.png',
            'original_name' => 'receipt.png',
            'mime_type' => 'image/png',
            'size' => 10,
        ];
    }

    public function pdf(): static
    {
        return $this->state(fn (array $attributes) => [
            'path' => "payments/{$attributes['expense_payment_id']}/".Str::random(40).'.pdf',
            'original_name' => 'invoice.pdf',
            'mime_type' => 'application/pdf',
        ]);
    }
}
