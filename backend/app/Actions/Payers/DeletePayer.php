<?php

namespace App\Actions\Payers;

use App\Exceptions\PayerInUseException;
use App\Models\Payer;
use Illuminate\Database\QueryException;

/**
 * Deletes a payer only when no payment references it. As for categories, the RESTRICT foreign
 * key is the check itself: attempting the delete and translating MySQL error 1451 is atomic,
 * whereas "count, then delete" races with a concurrent payment.
 */
final class DeletePayer
{
    /** MySQL ER_ROW_IS_REFERENCED_2: "Cannot delete or update a parent row". */
    private const int MYSQL_ROW_IS_REFERENCED = 1451;

    /**
     * @throws PayerInUseException
     */
    public function handle(Payer $payer): void
    {
        try {
            $payer->delete();
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) === self::MYSQL_ROW_IS_REFERENCED) {
                throw new PayerInUseException(previous: $exception);
            }

            throw $exception;
        }
    }
}
