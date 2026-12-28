<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tenancy;

use Closure;
use Haztakki\Recordings\Contracts\ResolvesCurrentTenant;
use Haztakki\Recordings\Recordings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use LogicException;

class Tenancy
{
    protected bool $isOverridden = false;

    protected int|string|null $overriddenKey = null;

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

    public function currentKey(): int|string|null
    {
        $model = $this->modelClass();

        if ($model === null) {
            return null;
        }

        $key = $this->isOverridden ? $this->overriddenKey : $this->resolver()->currentTenantKey();

        if ($key === null) {
            return null;
        }

        // A key from a request or a session is often text, and is compared with the recording's own. One that can't be
        // a key must never read as no tenant, which would let a change reach any of them.
        return Recordings::keyOf($model, $key) ?? throw new LogicException(sprintf('[%s] is not a key of [%s].', $key, $model));
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function runAs(int|string|null $tenantKey, Closure $callback): mixed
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

    public function requireCurrentKey(Model $model): int|string|null
    {
        if (! $this->isEnabled()) {
            return null;
        }

        return $this->currentKey() ?? throw new LogicException(sprintf(
            'No current tenant is set for [%s]. Set one through your tenant resolver, or call withoutTenant() to work across tenants.',
            $model::class,
        ));
    }

    // Every change to recordings takes this lock first and holds it until
    // the transaction ends, so changes in one tenant run one at a time.
    public function lock(int|string|null $tenantKey): void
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

    // With a current tenant set, a change must stay inside it. With none
    // set, as in a scheduled command, the change may reach any tenant.
    public function ensureCurrentAllows(int|string|null $tenantKey, string $message): void
    {
        $currentKey = $this->currentKey();

        if ($currentKey !== null && $currentKey !== $tenantKey) {
            throw new LogicException($message);
        }
    }

    public function ensureSameTenant(int|string|null $firstKey, int|string|null $secondKey, string $message): void
    {
        if ($this->isEnabled() && $firstKey !== $secondKey) {
            throw new LogicException($message);
        }
    }

    protected function resolver(): ResolvesCurrentTenant
    {
        $resolver = Config::get('haztakki-recordings.tenant.resolver');

        if (! is_string($resolver) || ! is_a($resolver, ResolvesCurrentTenant::class, true)) {
            throw new LogicException(sprintf('haztakki-recordings.tenant.resolver must implement [%s].', ResolvesCurrentTenant::class));
        }

        return App::make($resolver);
    }

    private function newTenant(): Model
    {
        $model = $this->modelClass() ?? throw new LogicException('Tenancy is off, so there is no tenant model.');

        return new $model;
    }
}
