<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures\Ulid;

use Haztakki\Recordings\Concerns\HasUlidKey;
use Haztakki\Recordings\Models\Recording as BaseRecording;

class Recording extends BaseRecording
{
    use HasUlidKey;
}
