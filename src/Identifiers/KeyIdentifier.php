<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Identifiers;

use Haztakki\Recordings\Contracts\Identifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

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
        $query->whereKey(in_array($query->getModel()->getKeyType(), ['int', 'integer'], true)
            ? array_values(array_map(intval(...), array_filter($identifiers, $this->isKey(...))))
            : $this->stringKeys($identifiers));
    }

    public function assign(Model $model): void {}

    // Applications store ULIDs and UUIDs in either case, and some databases compare case.
    /**
     * @param  array<mixed>  $identifiers
     * @return list<string>
     */
    protected function stringKeys(array $identifiers): array
    {
        $keys = array_filter($identifiers, fn (mixed $identifier): bool => is_string($identifier) && (Str::isUlid($identifier) || Str::isUuid($identifier)));

        return array_values(array_unique([
            ...array_map(Str::lower(...), $keys),
            ...array_map(Str::upper(...), $keys),
        ]));
    }

    protected function isKey(mixed $identifier): bool
    {
        // Postgres fails on a key given anything but digits, or a number too long for a bigint.
        return is_int($identifier) || (is_string($identifier) && ctype_digit($identifier) && strlen($identifier) <= 18);
    }
}
