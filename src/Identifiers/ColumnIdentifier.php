<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Identifiers;

use Haztakki\Recordings\Contracts\Identifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;

abstract class ColumnIdentifier implements Identifier
{
    abstract public function defineColumn(Blueprint $table): void;

    public function name(): string
    {
        return $this->column();
    }

    public function for(Model $model): string
    {
        return (string) $model->getAttribute($this->column());
    }

    public function scope(Builder $query, mixed $identifier): void
    {
        $this->scopeMany($query, [$identifier]);
    }

    public function scopeMany(Builder $query, array $identifiers): void
    {
        // Postgres fails on a uuid column given anything that isn't one.
        $valid = array_values(array_filter($identifiers, fn (mixed $identifier): bool => is_string($identifier) && $this->isValid($identifier)));

        $valid === []
            ? $query->whereKey([])
            : $query->whereIn($query->qualifyColumn($this->column()), $valid);
    }

    public function assign(Model $model): void
    {
        $identifier = $model->getAttribute($this->column());

        if (! is_string($identifier) || $identifier === '') {
            $model->setAttribute($this->column(), $this->generate());
        }
    }

    abstract protected function column(): string;

    abstract protected function generate(): string;

    abstract protected function isValid(string $identifier): bool;
}
