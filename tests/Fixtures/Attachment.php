<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Concerns\Recordable;
use Haztakki\Recordings\Contracts\PurgesPhysicalStorage;
use Haztakki\Recordings\Contracts\Versioned;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $path
 */
#[WithoutTimestamps]
class Attachment extends Model implements PurgesPhysicalStorage, Versioned
{
    use HasTestKey;
    use Recordable;

    /**
     * @var list<string>
     */
    public static array $purgedPaths = [];

    public function purgePhysicalStorage(): void
    {
        static::$purgedPaths[] = $this->path;
    }
}
