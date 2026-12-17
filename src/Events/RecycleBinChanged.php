<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Events;

use Haztakki\Recordings\Models\Recording;

readonly class RecycleBinChanged
{
    public function __construct(public Recording $recording) {}
}
