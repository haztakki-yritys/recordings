<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Contracts;

interface ResolvesCurrentTenant
{
    public function currentTenantKey(): int|string|null;
}
