<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Contracts;

/**
 * The purge calls this on every version before the rows are removed for good.
 */
interface PurgesPhysicalStorage
{
    public function purgePhysicalStorage(): void;
}
