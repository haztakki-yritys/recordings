<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Events;

readonly class RecordingsPurging
{
    // Sent inside the purge transaction just before the recordings go,
    // so that application tables pointing at them can let go first.
    /**
     * @param  list<int|string>  $recordingIds
     */
    public function __construct(public array $recordingIds) {}
}
