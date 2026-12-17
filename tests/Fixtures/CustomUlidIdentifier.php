<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Contracts\Identifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CustomUlidIdentifier implements Identifier
{
    public function name(): string
    {
        return 'ulid';
    }

    public function for(Model $model): string
    {
        return (string) $model->getAttribute('ulid');
    }

    public function scope(Builder $query, mixed $identifier): void
    {
        $this->scopeMany($query, [$identifier]);
    }

    public function scopeMany(Builder $query, array $identifiers): void
    {
        $query->whereIn($query->qualifyColumn('ulid'), array_values(array_filter($identifiers, fn (mixed $identifier): bool => is_string($identifier) && Str::isUlid($identifier))));
    }

    public function assign(Model $model): void
    {
        $model->setAttribute('ulid', $model->getAttribute('ulid') ?? (string) Str::ulid());
    }
}
