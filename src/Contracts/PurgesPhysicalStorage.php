<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Contracts;

interface PurgesPhysicalStorage
{
    // Called once the purge has committed, so the version's row is already gone.
    public function purgePhysicalStorage(): void;
}
