<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Concerns\Recordable;
use Haztakki\Recordings\Contracts\Versioned;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $name
 */
#[Unguarded]
#[WithoutTimestamps]
class Tag extends Model implements Versioned
{
    use Recordable;
}
