<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Identifiers;

use Haztakki\Recordings\Contracts\Identifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class KeyIdentifier implements Identifier
{
    public function name(): string
    {
        return 'id';
    }

    public function for(Model $model): string
    {
        return (string) $model->getKey();
    }

    public function scope(Builder $query, mixed $identifier): void
    {
        $this->scopeMany($query, [$identifier]);
    }

    public function scopeMany(Builder $query, array $identifiers): void
    {
        $query->whereKey(array_values(array_map(intval(...), array_filter($identifiers, $this->isKey(...)))));
    }

    public function assign(Model $model): void {}

    protected function isKey(mixed $identifier): bool
    {
        // Postgres fails on a key given anything but digits, or a number too long for a bigint.
        return is_int($identifier) || (is_string($identifier) && ctype_digit($identifier) && strlen($identifier) <= 18);
    }
}
