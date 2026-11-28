<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Events\RecordingsPurging;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Services\RecordingPurgeService;
use Haztakki\Recordings\Tests\Fixtures\Attachment;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    signIn();

    Attachment::$purgedPaths = [];
});

function discardRecording(Recording $recording): void
{
    recordingService()->archive($recording);
    recordingService()->discard($recording);
}

function purge(Recording $recording): void
{
    App::make(RecordingPurgeService::class)->purge(freshRecording($recording));
}

test('purging removes the subtree, every version and all history', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->revise($child, [
        'name' => 'Child again',
    ]);

    discardRecording($parent);
    purge($parent);

    expect(Recording::query()->withInactive()->count())->toBe(0)
        ->and(RecordingEvent::query()->count())->toBe(0)
        ->and(Note::query()->count())->toBe(0);
});

test('purging tells content with stored files to remove them, after the rows are gone', function (): void {
    $recording = recordingService()->record(new Attachment([
        'path' => 'files/first.pdf',
    ]));

    recordingService()->revise($recording, [
        'path' => 'files/second.pdf',
    ]);

    discardRecording($recording);
    purge($recording);

    expect(Attachment::$purgedPaths)->toEqualCanonicalizing(['files/first.pdf', 'files/second.pdf']);
});

test('purging announces the recordings it is about to remove', function (): void {
    Event::fake([RecordingsPurging::class]);

    $recording = recordNote();

    discardRecording($recording);
    purge($recording);

    Event::assertDispatched(RecordingsPurging::class, fn (RecordingsPurging $event): bool => $event->recordingIds === [$recording->getKey()]);
});

test('only discarded recordings can be purged', function (): void {
    purge(recordNote());
})
    ->throws(LogicException::class, 'Only discarded recordings can be purged.');

test('a recording recovered after it was loaded for purging is kept', function (): void {
    $recording = recordNote();

    discardRecording($recording);

    $loadedForPurge = freshRecording($recording);

    recordingService()->recoverDiscarded(freshRecording($recording));

    expect(fn () => App::make(RecordingPurgeService::class)->purge($loadedForPurge))
        ->toThrow(LogicException::class, 'Only discarded recordings can be purged')
        ->and(statusOf($recording))->toBe(RecordingStatus::Archived);
});

test('stored files are kept when the transaction around the purge rolls back', function (): void {
    $recording = recordingService()->record(new Attachment([
        'path' => 'files/kept.pdf',
    ]));

    discardRecording($recording);

    expect(fn () => DB::transaction(function () use ($recording): void {
        purge($recording);

        throw new RuntimeException('Something later failed.');
    }))->toThrow(RuntimeException::class);

    expect(Attachment::$purgedPaths)->toBe([])
        ->and(statusOf($recording))->toBe(RecordingStatus::Discarded);
});

test('purging a wider tree takes no more queries than a narrow one', function (): void {
    $queriesToPurge = function (int $children): int {
        $parent = recordNote('Parent');

        foreach (range(1, $children) as $number) {
            recordNote("Child {$number}", $parent);
        }

        discardRecording($parent);

        $loaded = freshRecording($parent);

        DB::flushQueryLog();
        DB::enableQueryLog();

        App::make(RecordingPurgeService::class)->purge($loaded);

        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queriesToPurge(5))->toBe($queriesToPurge(1));
});
