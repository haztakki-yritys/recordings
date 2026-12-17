<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Models\Collections;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * @template TKey of array-key
 * @template TModel of Model
 *
 * @extends Collection<TKey, TModel>
 */
class IdentifierKeyedCollection extends Collection
{
    // Laravel restores a queued collection by keying the models by their key,
    // then it looks each one up by the identifier it was queued with, so a
    // lookup by that identifier falls back to the model that carries it.
    public function offsetExists($key): bool
    {
        return parent::offsetExists($key) || $this->carrying($key) !== null;
    }

    public function offsetGet($key): mixed
    {
        return parent::offsetExists($key) ? parent::offsetGet($key) : $this->carrying($key);
    }

    /**
     * @return TModel|null
     */
    private function carrying(mixed $identifier): ?Model
    {
        if (! is_int($identifier) && ! is_string($identifier)) {
            return null;
        }

        return $this->first(fn (Model $model): bool => method_exists($model, 'identifier')
            && (string) $model->identifier() === (string) $identifier);
    }
}
