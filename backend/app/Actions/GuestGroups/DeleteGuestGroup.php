<?php

namespace App\Actions\GuestGroups;

use App\Exceptions\GuestGroupInUseException;
use App\Models\GuestGroup;
use Illuminate\Database\QueryException;

/**
 * Deletes a guest group only when no envelope references it, trashed envelopes included. As for
 * payers, the RESTRICT foreign key is the check itself: attempting the delete and translating
 * MySQL error 1451 is atomic, whereas "count, then delete" races with a concurrent envelope.
 */
final class DeleteGuestGroup
{
    /** MySQL ER_ROW_IS_REFERENCED_2: "Cannot delete or update a parent row". */
    private const int MYSQL_ROW_IS_REFERENCED = 1451;

    /**
     * @throws GuestGroupInUseException
     */
    public function handle(GuestGroup $group): void
    {
        try {
            $group->delete();
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) === self::MYSQL_ROW_IS_REFERENCED) {
                throw new GuestGroupInUseException(previous: $exception);
            }

            throw $exception;
        }
    }
}
