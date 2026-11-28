<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Enums;

enum RecordingStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
    case Discarded = 'discarded';
}
