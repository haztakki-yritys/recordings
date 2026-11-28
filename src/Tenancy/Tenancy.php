<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tenancy;

use Closure;
use Haztakki\Recordings\Contracts\ResolvesCurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use LogicException;

/**
 * Reads the tenancy settings. Every method is safe to call when tenancy is
 * off, so callers never need to check first.
 */
class Tenancy
{
    protected bool $isOverridden = false;

    protected ?int $overriddenKey = null;

    public function isEnabled(): bool
    {
        return $this->modelClass() !== null;
    }

    /**
     * @return class-string<Model>|null
     */
    public function modelClass(): ?string
    {
        $model = Config::get('haztakki-recordings.tenant.model');

        if ($model === null || $model === '') {
            return null;
        }

        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            throw new LogicException('haztakki-recordings.tenant.model must be an Eloquent model.');
        }

        return $model;
    }

    public function column(): string
    {
        $column = Config::get('haztakki-recordings.tenant.column');

        if (is_string($column) && $column !== '') {
            return $column;
        }

        return $this->newTenant()->getForeignKey();
    }

    public function currentKey(): ?int
    {
        if (! $this->isEnabled()) {
            return null;
        }

        if ($this->isOverridden) {
            return $this->overriddenKey;
        }

        return $this->resolver()->currentTenantKey();
    }

    /**
     * Runs the callback as the given tenant, whatever the resolver says, as
     * the Recycle Bin does when it works through every tenant in turn.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function runAs(?int $tenantKey, Closure $callback): mixed
    {
        [$wasOverridden, $previousKey] = [$this->isOverridden, $this->overriddenKey];

        $this->isOverridden = true;
        $this->overriddenKey = $tenantKey;

        try {
            return $callback();
        } finally {
            $this->isOverridden = $wasOverridden;
            $this->overriddenKey = $previousKey;
        }
    }

    public function requireCurrentKey(Model $model): ?int
    {
        if (! $this->isEnabled()) {
            return null;
        }

        return $this->currentKey() ?? throw new LogicException(sprintf(
            'No current tenant is set for [%s]. Set one through your tenant resolver, or call withoutTenant() to work across tenants.',
            $model::class,
        ));
    }

    /**
     * Holds until the current transaction ends. Every change to recordings
     * takes this lock first, so changes in one tenant run one at a time.
     */
    public function lock(?int $tenantKey): void
    {
        if (! $this->isEnabled() || $tenantKey === null) {
            return;
        }

        $this->newTenant()
            ->newQuery()
            ->whereKey($tenantKey)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * With a current tenant set, a change must stay inside it. With none set,
     * as in a scheduled command, the change may reach any tenant.
     */
    public function ensureCurrentAllows(?int $tenantKey, string $message): void
    {
        $currentKey = $this->currentKey();

        if ($currentKey !== null && $currentKey !== $tenantKey) {
            throw new LogicException($message);
        }
    }

    public function ensureSameTenant(?int $firstKey, ?int $secondKey, string $message): void
    {
        if ($this->isEnabled() && $firstKey !== $secondKey) {
            throw new LogicException($message);
        }
    }

    protected function newTenant(): Model
    {
        $model = $this->modelClass() ?? throw new LogicException('Tenancy is off, so there is no tenant model.');

        return new $model;
    }

    protected function resolver(): ResolvesCurrentTenant
    {
        $resolver = Config::get('haztakki-recordings.tenant.resolver');

        if (! is_string($resolver) || ! is_a($resolver, ResolvesCurrentTenant::class, true)) {
            throw new LogicException(sprintf('haztakki-recordings.tenant.resolver must implement [%s].', ResolvesCurrentTenant::class));
        }

        return App::make($resolver);
    }
}
