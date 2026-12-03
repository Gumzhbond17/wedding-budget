<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\PaymentMethod;
use Database\Factories\ExpensePaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One payment against an expense. Not fillable on purpose:
 * - currency: copied from the expense (a composite FK enforces the match);
 * - exchange_rate and base_amount: set by the currency conversion service.
 * Receipt files are separate rows (ExpensePaymentReceipt), written only by the upload handler.
 * payer_id is fillable, but ManageExpensePayment checks it belongs to the expense's wedding.
 */
#[Fillable(['amount', 'paid_date', 'payment_method', 'payer_id', 'notes'])]
class ExpensePayment extends Model
{
    /** @use HasFactory<ExpensePaymentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'currency' => Currency::class,
            'exchange_rate' => 'decimal:8',
            'base_amount' => 'decimal:2',
            'paid_date' => 'date',
            'payment_method' => PaymentMethod::class,
        ];
    }

    /**
     * @return BelongsTo<Expense, $this>
     */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    /**
     * Who paid, from the wedding's payer list (Settings); null when not recorded.
     *
     * @return BelongsTo<Payer, $this>
     */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    /**
     * Receipt files in upload order, which is also the order the gallery shows them in.
     *
     * @return HasMany<ExpensePaymentReceipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(ExpensePaymentReceipt::class)->orderBy('id');
    }
}
