<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Services\RecordingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RecordsNoteInJob implements ShouldQueue
{
    use Queueable;

    public static int|string|null $creatorKey = null;

    public function handle(RecordingService $recordingService): void
    {
        static::$creatorKey = $recordingService->record(new Note([
            'name' => 'Written by a job',
        ]))->creator_id;
    }
}
