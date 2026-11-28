<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Models\Scopes;

use Haztakki\Recordings\Enums\RecordingStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
class ActiveRecordingScope implements Scope
{
    /**
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('status'), RecordingStatus::Active);
    }
}
