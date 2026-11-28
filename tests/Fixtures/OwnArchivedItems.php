<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Contracts\DecidesRecycleBinVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OwnArchivedItems implements DecidesRecycleBinVisibility
{
    public function limitToVisible(Builder $query, Model $user): void
    {
        $query->where('recordings.creator_id', $user->getKey());
    }
}
