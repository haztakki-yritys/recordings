<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Events;

use Haztakki\Recordings\Models\Recording;

/**
 * Sent after someone restores an item or deletes it forever, so the app can
 * tell open pages.
 */
readonly class RecycleBinChanged
{
    public function __construct(public Recording $recording) {}
}
