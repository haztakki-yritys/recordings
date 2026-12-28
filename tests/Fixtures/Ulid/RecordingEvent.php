<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures\Ulid;

use Haztakki\Recordings\Concerns\HasUlidKey;
use Haztakki\Recordings\Models\RecordingEvent as BaseRecordingEvent;

class RecordingEvent extends BaseRecordingEvent
{
    use HasUlidKey;
}
