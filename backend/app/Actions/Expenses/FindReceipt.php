<?php

namespace App\Actions\Expenses;

use App\Models\ExpensePaymentReceipt;

/**
 * Looks up the receipt behind a signed receipt URL. Callers run this only after the signature
 * was verified (see ReceiptDownloadController), so unknown and foreign ids are indistinguishable.
 */
final class FindReceipt
{
    public function handle(string $receiptId): ?ExpensePaymentReceipt
    {
        return ExpensePaymentReceipt::query()->find($receiptId);
    }
}
