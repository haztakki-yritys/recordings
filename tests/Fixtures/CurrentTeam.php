<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Contracts\ResolvesCurrentTenant;

class CurrentTeam implements ResolvesCurrentTenant
{
    public static int|string|null $teamKey = null;

    public function currentTenantKey(): int|string|null
    {
        return static::$teamKey;
    }
}
