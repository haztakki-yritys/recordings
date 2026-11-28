<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Contracts;

use Haztakki\Recordings\Models\Recording;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

interface DecidesRecycleBinVisibility
{
    /**
     * Narrows a query of archived recordings to the ones the person may see.
     *
     * @param  Builder<Recording>  $query
     */
    public function limitToVisible(Builder $query, Model $user): void;
}
