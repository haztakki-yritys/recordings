<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Contracts;

use Illuminate\Database\Eloquent\Model;

interface DecidesRecycleBinRetention
{
    // Null keeps an archived item until someone restores or deletes it.
    public function archivedRetentionInDays(?Model $tenant): ?int;

    // Zero lets the purge remove an item as soon as it is deleted forever.
    public function discardedRetentionInDays(?Model $tenant): int;
}
