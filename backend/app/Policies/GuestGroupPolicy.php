<?php

namespace App\Policies;

use App\Models\GuestGroup;
use App\Models\Wedding;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends WeddingScopedPolicy<GuestGroup>
 */
class GuestGroupPolicy extends WeddingScopedPolicy
{
    /**
     * @param  GuestGroup  $model
     */
    protected function weddingOf(Model $model): Wedding
    {
        return $model->wedding;
    }
}
