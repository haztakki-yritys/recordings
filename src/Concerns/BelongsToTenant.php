<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Concerns;

use Haztakki\Recordings\Models\Scopes\TenantScope;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\App;
use LogicException;

/**
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        // The scope is always registered and checks the settings when it runs,
        // so turning tenancy on or off never depends on when a model booted.
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $tenancy = App::make(Tenancy::class);

            if ($tenancy->isEnabled() && $model->getAttribute($tenancy->column()) === null) {
                $model->setAttribute($tenancy->column(), $tenancy->requireCurrentKey($model));
            }
        });
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function tenant(): BelongsTo
    {
        $tenancy = App::make(Tenancy::class);

        $model = $tenancy->modelClass() ?? throw new LogicException('Tenancy is off, so recordings have no tenant.');

        return $this->belongsTo($model, $tenancy->column());
    }

    public function tenantKey(): int|string|null
    {
        $tenancy = App::make(Tenancy::class);

        $model = $tenancy->modelClass();

        if ($model === null) {
            return null;
        }

        return Recordings::keyOf($model, $this->getAttribute($tenancy->column()));
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withoutTenant(Builder $query): void
    {
        $query->withoutGlobalScope(TenantScope::class);
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function whereTenant(Builder $query, Model|int|string|null $tenant): void
    {
        $tenancy = App::make(Tenancy::class);

        $query->withoutGlobalScope(TenantScope::class)
            ->where($this->qualifyColumn($tenancy->column()), $tenant instanceof Model ? $tenant->getKey() : $tenant);
    }
}
