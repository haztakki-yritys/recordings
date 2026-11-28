<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Models\Scopes;

use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\App;

/**
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
class TenantScope implements Scope
{
    /**
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $tenancy = App::make(Tenancy::class);

        if (! $tenancy->isEnabled()) {
            return;
        }

        $builder->where($model->qualifyColumn($tenancy->column()), $tenancy->requireCurrentKey($model));
    }
}
