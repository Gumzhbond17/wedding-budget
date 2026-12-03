<?php

namespace App\Models;

use Database\Factories\ExpensePaymentReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One receipt file of a payment (a payment holds up to ManageExpensePayment::MAX_RECEIPTS).
 * Nothing is fillable: every column is set by the upload handler after MIME and size validation,
 * never from request input. path is hidden so a storage path never leaks into serialized output.
 */
#[Fillable([])]
#[Hidden(['path'])]
class ExpensePaymentReceipt extends Model
{
    /** @use HasFactory<ExpensePaymentReceiptFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ExpensePayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(ExpensePayment::class, 'expense_payment_id');
    }

    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }
}
