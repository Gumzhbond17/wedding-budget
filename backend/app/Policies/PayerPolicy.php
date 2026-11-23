<?php

namespace App\Policies;

use App\Models\Payer;
use App\Models\Wedding;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends WeddingScopedPolicy<Payer>
 */
class PayerPolicy extends WeddingScopedPolicy
{
    /**
     * @param  Payer  $model
     */
    protected function weddingOf(Model $model): Wedding
    {
        return $model->wedding;
    }
}
