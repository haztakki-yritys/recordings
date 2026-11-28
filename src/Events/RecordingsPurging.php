<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Events;

/**
 * Sent inside the purge transaction just before the recordings are removed,
 * so app tables that point at them can let go first.
 */
readonly class RecordingsPurging
{
    /**
     * @param  list<int>  $recordingIds
     */
    public function __construct(public array $recordingIds) {}
}
