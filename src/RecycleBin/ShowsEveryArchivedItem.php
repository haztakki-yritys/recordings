<?php

declare(strict_types=1);

namespace Haztakki\Recordings\RecycleBin;

use Haztakki\Recordings\Contracts\DecidesRecycleBinVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ShowsEveryArchivedItem implements DecidesRecycleBinVisibility
{
    public function limitToVisible(Builder $query, Model $user): void {}
}
