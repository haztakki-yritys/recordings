<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Concerns;

use Haztakki\Recordings\Identifiers\SqidIdentifier;
use Haztakki\Recordings\Models\Collections\IdentifierKeyedCollection;
use Haztakki\Recordings\Recordings;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use RedExplosion\Sqids\Concerns\HasSqids;

/**
 * @mixin Model
 */
trait HasConfiguredIdentifier
{
    use HasSqids;

    public static function bootHasConfiguredIdentifier(): void
    {
        static::creating(function (Model $model): void {
            Recordings::identifier()->assign($model);
        });
    }

    /**
     * @param  array<mixed>  $identifiers
     * @return list<int|string>
     */
    public static function keysFromIdentifiers(array $identifiers): array
    {
        $query = static::query()
            ->withoutGlobalScopes()
            ->whereIdentifierIn($identifiers);

        return array_values(array_map(Recordings::key(...), $query
            ->pluck($query->getModel()->getQualifiedKeyName())
            ->all()));
    }

    /**
     * @template TModel of Model
     *
     * @param  iterable<TModel>  $models
     * @param  list<int|string>  $identifiers
     * @return list<TModel>
     */
    public static function inIdentifierOrder(iterable $models, array $identifiers): array
    {
        $positions = array_flip(array_map(strval(...), $identifiers));
        $sorted = [...$models];

        usort($sorted, fn (Model $first, Model $second): int => static::identifierPosition($first, $positions) <=> static::identifierPosition($second, $positions));

        return $sorted;
    }

    public function identifier(): string
    {
        return Recordings::identifier()->for($this);
    }

    public function getRouteKeyName(): string
    {
        return Recordings::identifier()->name();
    }

    public function getRouteKey(): string
    {
        return $this->identifier();
    }

    /**
     * @param  Model|Builder<static>|Relation<static, Model, mixed>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Builder<static>|Relation<static, Model, mixed>
     */
    public function resolveRouteBindingQuery($query, $value, $field = null): Builder|Relation
    {
        // Laravel passes the model itself, not a builder, for a scoped child binding.
        if ($query instanceof Model) {
            /**
             * @var Builder<static> $query
             */
            $query = $query->newQuery();
        }

        if ($field !== null && $field !== $this->getRouteKeyName()) {
            return $query->where($field, $value);
        }

        $query->whereIdentifier($value);

        return $query;
    }

    public function getQueueableId(): mixed
    {
        return $this->identifier();
    }

    /**
     * @param  array<int, mixed>|int|string  $ids
     * @return Builder<static>
     */
    public function newQueryForRestoration($ids): Builder
    {
        return $this->newQueryWithoutScopes()
            ->whereIdentifierIn(is_array($ids) ? $ids : [$ids]);
    }

    /**
     * @param  array<int, static>  $models
     * @return IdentifierKeyedCollection<int, static>
     */
    public function newCollection(array $models = []): IdentifierKeyedCollection
    {
        return new IdentifierKeyedCollection($models);
    }

    /**
     * @param  array<string, int>  $positions
     */
    protected static function identifierPosition(Model $model, array $positions): int
    {
        return $positions[Recordings::identifier()->for($model)] ?? PHP_INT_MAX;
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function whereIdentifier(Builder $query, mixed $identifier): void
    {
        Recordings::identifier()->scope($query, $identifier);
    }

    /**
     * @param  Builder<static>  $query
     * @param  array<mixed>  $identifiers
     */
    #[Scope]
    protected function whereIdentifierIn(Builder $query, array $identifiers): void
    {
        Recordings::identifier()->scopeMany($query, $identifiers);
    }

    // The sqid is only added to arrays and JSON when it is the identifier.
    protected function initializeHasSqids(): void
    {
        if (Recordings::identifier() instanceof SqidIdentifier) {
            $this->append(['sqid']);
        }
    }
}
