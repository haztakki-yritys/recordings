<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Contracts\DecidesRecycleBinRetention;
use Illuminate\Database\Eloquent\Model;

class RetentionByTeam implements DecidesRecycleBinRetention
{
    /**
     * @var array<int, int>
     */
    public static array $discardedDaysByTeam = [];

    public function archivedRetentionInDays(?Model $tenant): ?int
    {
        return null;
    }

    public function discardedRetentionInDays(?Model $tenant): int
    {
        return static::$discardedDaysByTeam[$tenant?->getKey()] ?? 90;
    }
}
