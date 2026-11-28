<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Foundation\Auth\User as Authenticatable;

#[Unguarded]
#[WithoutTimestamps]
class User extends Authenticatable {}
