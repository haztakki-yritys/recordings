<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Events\RecordingsPurging;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Tests\Fixtures\Attachment;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    signIn();

    Attachment::$purgedPaths = [];
});

it('removes the subtree, every version, and all history when purging', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->revise($child, [
        'name' => 'Child again',
    ]);

    archiveOrDiscard($parent, RecordingStatus::Discarded);

    purge($parent);

    $remainingRecordings = Recording::query()
        ->withInactive()
        ->count();

    expect($remainingRecordings)->toBe(0)
        ->and(RecordingEvent::query()->count())->toBe(0)
        ->and(Note::query()->count())->toBe(0);
});

it('tells content with stored files to remove them once its rows are purged', function (): void {
    $recording = recordingService()->record(new Attachment([
        'path' => 'files/first.pdf',
    ]));

    recordingService()->revise($recording, [
        'path' => 'files/second.pdf',
    ]);

    archiveOrDiscard($recording, RecordingStatus::Discarded);

    purge($recording);

    expect(Attachment::$purgedPaths)->toEqualCanonicalizing(['files/first.pdf', 'files/second.pdf']);
});

it('announces the recordings a purge is about to remove', function (): void {
    Event::fake([RecordingsPurging::class]);

    $recording = recordNote();

    archiveOrDiscard($recording, RecordingStatus::Discarded);

    purge($recording);

    Event::assertDispatched(RecordingsPurging::class, fn (RecordingsPurging $event): bool => $event->recordingIds === [$recording->getKey()]);
});

it('purges only discarded recordings', function (): void {
    purge(recordNote());
})
    ->throws(LogicException::class, 'Only discarded recordings can be purged.');

it('keeps a recording recovered after it was loaded for purging', function (): void {
    $recording = recordNote();

    archiveOrDiscard($recording, RecordingStatus::Discarded);

    $loadedForPurge = freshRecording($recording);

    recordingService()->recoverDiscarded(freshRecording($recording));

    expect(fn () => purgeService()->purge($loadedForPurge))
        ->toThrow(LogicException::class, 'Only discarded recordings can be purged')
        ->and(statusOf($recording))->toBe(RecordingStatus::Archived);
});

it('keeps stored files when the transaction around the purge rolls back', function (): void {
    $recording = recordingService()->record(new Attachment([
        'path' => 'files/kept.pdf',
    ]));

    archiveOrDiscard($recording, RecordingStatus::Discarded);

    expect(fn () => DB::transaction(function () use ($recording): void {
        purge($recording);

        throw new RuntimeException('Something later failed.');
    }))->toThrow(RuntimeException::class);

    expect(Attachment::$purgedPaths)->toBe([])
        ->and(statusOf($recording))->toBe(RecordingStatus::Discarded);
});

it('purges a wider tree in no more queries than a narrow one', function (): void {
    $queriesToPurge = function (int $children): int {
        $parent = recordNote('Parent');

        foreach (range(1, $children) as $number) {
            recordNote("Child {$number}", $parent);
        }

        archiveOrDiscard($parent, RecordingStatus::Discarded);

        $loaded = freshRecording($parent);

        DB::flushQueryLog();
        DB::enableQueryLog();

        purgeService()->purge($loaded);

        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queriesToPurge(5))->toBe($queriesToPurge(1));
});
