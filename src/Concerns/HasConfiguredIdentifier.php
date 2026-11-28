<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Concerns;

use Haztakki\Recordings\Models\Collections\IdentifierKeyedCollection;
use Haztakki\Recordings\Recordings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RedExplosion\Sqids\Concerns\HasSqids;

/**
 * Shows the model outside the app by the configured identifier, so route
 * binding, queued jobs and the Recycle Bin all use the id, uuid or sqid
 * the app has chosen, while the numeric key stays the internal key.
 *
 * @mixin Model
 */
trait HasConfiguredIdentifier
{
    use HasSqids;

    public static function bootHasConfiguredIdentifier(): void
    {
        static::creating(function (Model $model): void {
            $uuid = $model->getAttribute('uuid');

            if (! is_string($uuid) || $uuid === '') {
                $model->setAttribute('uuid', (string) Str::uuid());
            }
        });
    }

    public static function identifierName(): string
    {
        return Recordings::identifier();
    }

    /**
     * @param  array<mixed>  $identifiers
     * @return list<int>
     */
    public static function keysFromIdentifiers(array $identifiers): array
    {
        $keys = match (static::identifierName()) {
            'sqid' => array_map(fn (mixed $sqid): ?int => is_string($sqid) ? static::keyFromSqid($sqid) : null, $identifiers),
            'uuid' => static::keysFromUuids($identifiers),
            default => array_map(fn (mixed $key): ?int => static::isValidIdentifier('id', $key) ? (int) $key : null, $identifiers),
        };

        return array_values(array_filter($keys, is_int(...)));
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

    public function identifier(): int|string
    {
        $identifier = $this->getAttribute(static::identifierName());

        return is_int($identifier) ? $identifier : (string) $identifier;
    }

    public function getRouteKeyName(): string
    {
        return static::identifierName();
    }

    /**
     * A value that can't be the identifier finds nothing. Postgres would
     * otherwise fail on a uuid column given "88", or a key given a uuid.
     *
     * @param  Builder<static>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Builder<static>
     */
    public function resolveRouteBindingQuery($query, $value, $field = null): Builder
    {
        $field ??= $this->getRouteKeyName();

        if (! static::isValidIdentifier($field, $value)) {
            return $query->whereKey([]);
        }

        return $field === 'sqid' ? $query->whereSqid($value) : parent::resolveRouteBindingQuery($query, $value, $field);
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
        $query = $this->newQueryWithoutScopes();
        $identifiers = is_array($ids) ? $ids : [$ids];

        if (static::identifierName() === 'uuid') {
            return $query->whereIn($this->qualifyColumn('uuid'), static::validUuids($identifiers));
        }

        return $query->whereKey(static::keysFromIdentifiers($identifiers));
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
     * @param  array<mixed>  $uuids
     * @return list<int>
     */
    protected static function keysFromUuids(array $uuids): array
    {
        $uuids = static::validUuids($uuids);

        if ($uuids === []) {
            return [];
        }

        $query = static::query()->withoutGlobalScopes();
        $model = $query->getModel();

        return array_values(array_map(intval(...), $query
            ->whereIn($model->qualifyColumn('uuid'), $uuids)
            ->pluck($model->getKeyName())
            ->all()));
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    protected static function validUuids(array $values): array
    {
        return array_values(array_filter($values, fn (mixed $value): bool => static::isValidIdentifier('uuid', $value)));
    }

    /**
     * Sqids are checked when they are decoded, so only keys and
     * uuids need checking before they reach the database.
     */
    protected static function isValidIdentifier(string $field, mixed $value): bool
    {
        return match ($field) {
            'uuid' => is_string($value) && Str::isUuid($value),
            'id' => is_int($value) || (is_string($value) && ctype_digit($value) && strlen($value) <= 18),
            default => true,
        };
    }

    /**
     * @param  array<string, int>  $positions
     */
    protected static function identifierPosition(Model $model, array $positions): int
    {
        return $positions[(string) $model->getAttribute(static::identifierName())] ?? PHP_INT_MAX;
    }

    /**
     * The sqid is only added to arrays and JSON when it is the identifier.
     */
    protected function initializeHasSqids(): void
    {
        if (static::identifierName() === 'sqid') {
            $this->append(['sqid']);
        }
    }
}
