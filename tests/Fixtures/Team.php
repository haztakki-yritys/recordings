<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

#[WithoutTimestamps]
class Team extends Model
{
    use HasTestKey;
}
