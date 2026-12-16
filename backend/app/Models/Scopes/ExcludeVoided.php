<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * A voided record is kept for audit and counts for nothing. Applied to the model, so every ordinary read
 * leaves it out without having to remember to.
 *
 * It does NOT reach a query that only JOINS the table, or the query builder: those filter `voided_at`
 * themselves, and VoidedRecordsGuardTest fails when one forgets.
 */
class ExcludeVoided implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereNull($model->qualifyColumn('voided_at'));
    }
}
