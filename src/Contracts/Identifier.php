<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

interface Identifier
{
    public function name(): string;

    public function for(Model $model): string;

    /**
     * @param  Builder<covariant Model>  $query
     */
    public function scope(Builder $query, mixed $identifier): void;

    /**
     * @param  Builder<covariant Model>  $query
     * @param  array<mixed>  $identifiers
     */
    public function scopeMany(Builder $query, array $identifiers): void;

    public function assign(Model $model): void;
}
