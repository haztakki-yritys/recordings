<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Identifiers;

use Haztakki\Recordings\Contracts\Identifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use RedExplosion\Sqids\Sqids;
use RedExplosion\Sqids\Support\Config;

class SqidIdentifier implements Identifier
{
    public function name(): string
    {
        return 'sqid';
    }

    public function for(Model $model): string
    {
        $this->ensureIntegerKey($model);

        return Sqids::forModel($model) ?? '';
    }

    public function scope(Builder $query, mixed $identifier): void
    {
        $this->scopeMany($query, [$identifier]);
    }

    public function scopeMany(Builder $query, array $identifiers): void
    {
        $model = $query->getModel();

        $this->ensureIntegerKey($model);

        $keys = array_map(fn (mixed $identifier): ?int => is_string($identifier) ? $this->key($model, $identifier) : null, $identifiers);

        $query->whereKey(array_values(array_filter($keys, is_int(...))));
    }

    public function assign(Model $model): void
    {
        $this->ensureIntegerKey($model);
    }

    protected function ensureIntegerKey(Model $model): void
    {
        if (! in_array($model->getKeyType(), ['int', 'integer'], true)) {
            throw new LogicException(sprintf('SqidIdentifier is made from integer keys, and [%s] has another type. Choose another identifier, such as KeyIdentifier.', $model::class));
        }
    }

    protected function key(Model $model, string $identifier): ?int
    {
        $sqid = Str::afterLast($identifier, Config::separator());

        if (Str::length($sqid) < Config::minLength()) {
            return null;
        }

        return Sqids::decodeId($model::class, $sqid)[0] ?? null;
    }
}
