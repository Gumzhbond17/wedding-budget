<?php

namespace App\Actions\Payers;

use App\Models\Payer;
use App\Models\Wedding;
use Illuminate\Database\Eloquent\Collection;

/**
 * A wedding's payers by name, with how many payments each has. Not paginated: a wedding has a
 * handful of payers.
 */
final class ListPayers
{
    /**
     * @return Collection<int, Payer>
     */
    public function handle(Wedding $wedding): Collection
    {
        return $wedding->payers()->withCount('payments')->orderBy('name')->orderBy('id')->get();
    }
}
