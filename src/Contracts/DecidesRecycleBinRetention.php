<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Contracts;

use Illuminate\Database\Eloquent\Model;

interface DecidesRecycleBinRetention
{
    /**
     * Days an archived item waits before it is deleted forever, or null to
     * keep it until someone restores or deletes it.
     */
    public function archivedRetentionInDays(?Model $tenant): ?int;

    /**
     * Days an item deleted forever waits before the purge removes it, where
     * zero removes it at once.
     */
    public function discardedRetentionInDays(?Model $tenant): int;
}
