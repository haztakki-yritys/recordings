<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

// For a subclass of one of the package's models whose `id` is a ULID. It's Laravel's HasUlids, which can't be
// added on its own, as it and the package's models both say how a model is found from a route.
/**
 * @mixin Model
 */
trait HasUlidKey
{
    use HasUlids;

    // Laravel's own answer changes once the model is set up, after its casts have asked what type the key is.
    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return [$this->getKeyName()];
    }

    /**
     * @param  Model|Builder<static>|Relation<static, Model, mixed>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Builder<static>|Relation<static, Model, mixed>
     */
    public function resolveRouteBindingQuery($query, $value, $field = null): Builder|Relation
    {
        return parent::resolveRouteBindingQuery($query, $value, $field);
    }
}
