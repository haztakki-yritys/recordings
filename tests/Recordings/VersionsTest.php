<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Haztakki\Recordings\Tests\Fixtures\TimestampedNote;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->user = signIn();
});

function recordTimestampedNote(string $name): Recording
{
    return recordingService()->record(new TimestampedNote([
        'name' => $name,
    ]));
}

it('holds the position and content of a freshly recorded item in memory', function (): void {
    $note = new Note([
        'name' => 'Plan',
    ]);

    $recording = recordingService()->record($note);

    DB::enableQueryLog();

    expect($recording->position)->toBe(0)
        ->and($recording->recordableAs(Note::class))->toBe($note)
        ->and(DB::getQueryLog())->toBe([]);
});

it('records only new content', function (): void {
    $recording = recordNote();

    recordingService()->record($recording->recordableAs(Note::class));
})
    ->throws(LogicException::class, 'Only new content can be recorded');

it('knows the recording of a history entry and who made it', function (): void {
    $recording = recordNote();

    $created = latestHistoryEntryOf($recording);

    expect($created->recording->is($recording))->toBeTrue()
        ->and($created->creator?->is($this->user))->toBeTrue();
});

it('writes a new version to history with the version it replaced', function (): void {
    $recording = recordNote('Plan');
    $firstVersionKey = $recording->recordable_id;

    recordingService()->revise($recording, [
        'name' => 'Better plan',
    ]);

    $updated = latestHistoryEntryOf($recording);

    expect($updated->previous_recordable_id)->toBe($firstVersionKey)
        ->and($updated->recordable_id)->toBe($recording->recordable_id);
});

it('changes versioned and excluded columns together in one revision', function (): void {
    $recording = recordNote('Plan');
    $firstVersionKey = $recording->recordable_id;

    recordingService()->revise($recording, [
        'name' => 'Better plan',
        'view_count' => 3,
    ]);

    $firstVersion = Note::query()
        ->findOrFail($firstVersionKey);

    expect(noteOf($recording)->name)->toBe('Better plan')
        ->and(noteOf($recording)->view_count)->toBe(3)
        ->and($firstVersion->name)->toBe('Plan')
        ->and($firstVersion->view_count)->toBe(0);
});

it('carries the columns excluded from history forward to a new version', function (): void {
    $recording = recordNote('Plan');

    recordingService()->revise($recording, [
        'view_count' => 3,
    ]);

    recordingService()->revise($recording, [
        'name' => 'Better plan',
    ]);

    expect(noteOf($recording)->view_count)->toBe(3);
});

it('writes nothing when a revision changes nothing', function (): void {
    $recording = recordNote('Plan');

    recordingService()->revise($recording, [
        'name' => 'Plan',
    ]);

    $versionCount = Note::query()
        ->count();

    expect(actionsInHistoryOf($recording))->toBe([RecordingAction::Created])
        ->and($versionCount)->toBe(1);
});

it("refuses to let a revision set the new version's key or creation date", function (): void {
    $recording = recordTimestampedNote('First title');
    $firstVersion = $recording->recordableAs(TimestampedNote::class);

    recordingService()->revise($recording, [
        'id' => $firstVersion->getKey(),
        'created_at' => '2001-01-01 00:00:00',
        'name' => 'Second title',
    ]);

    $latest = freshRecording($recording)->recordableAs(TimestampedNote::class);

    expect($latest->isNot($firstVersion))->toBeTrue()
        ->and($latest->name)->toBe('Second title')
        ->and($latest->created_at?->year)->not->toBe(2001);
});

it('builds a revision from a stale copy on the latest version', function (): void {
    $recording = recordTimestampedNote('First title');

    $staleCopy = Recordings::recordings()
        ->with('recordable')
        ->findOrFail($recording->getKey());

    recordingService()->revise($recording, [
        'name' => 'Second title',
    ]);

    recordingService()->revise($staleCopy, [
        'body' => 'Written later',
    ]);

    $latest = $staleCopy->recordableAs(TimestampedNote::class);

    expect($latest->name)->toBe('Second title')
        ->and($latest->body)->toBe('Written later');
});

it('keeps the counts a recording was loaded with after a revision', function (): void {
    $first = recordNote('First');

    recordNote('Child', $first);
    recordNote('Second');

    $listed = Recordings::recordings()
        ->whereNull('parent_id')
        ->orderBy('id')
        ->with('recordable')
        ->withCount('children')
        ->get()
        ->firstOrFail();

    recordingService()->revise($listed, [
        'name' => 'First, edited',
    ]);

    expect($listed->recordableAs(Note::class)->name)->toBe('First, edited')
        ->and($listed->children_count)->toBe(1);
});

it('reuses the earlier version instead of copying it when rolling back', function (): void {
    $recording = recordNote('Plan');
    $created = latestHistoryEntryOf($recording);

    recordingService()->revise($recording, [
        'name' => 'Better plan',
    ]);

    recordingService()->rollBackTo($recording, $created);

    $versionCount = Note::query()
        ->count();

    expect($recording->recordable_id)->toBe($created->recordable_id)
        ->and(actionsInHistoryOf($recording))->toBe([RecordingAction::Created, RecordingAction::Updated, RecordingAction::RolledBack])
        ->and($versionCount)->toBe(2);
});

it('writes nothing when rolling back to the version already current', function (): void {
    $recording = recordNote();

    recordingService()->rollBackTo($recording, latestHistoryEntryOf($recording));

    expect(actionsInHistoryOf($recording))->toBe([RecordingAction::Created]);
});

it('keeps the current values of columns excluded from history when rolling back', function (): void {
    $recording = recordNote('Plan');
    $created = latestHistoryEntryOf($recording);

    recordingService()->revise($recording, [
        'name' => 'Better plan',
    ]);

    recordingService()->revise($recording, [
        'view_count' => 7,
    ]);

    recordingService()->rollBackTo($recording, $created);

    expect(noteOf($recording)->name)->toBe('Plan')
        ->and(noteOf($recording)->view_count)->toBe(7);
});

it('touches a restored version when it becomes current again', function (int $viewCountBeforeRollBack): void {
    Date::setTestNow('2026-11-20 09:00:00');

    $recording = recordTimestampedNote('First title');
    $created = latestHistoryEntryOf($recording);

    Date::setTestNow('2026-11-20 10:00:00');

    recordingService()->revise($recording, [
        'name' => 'Second title',
        'view_count' => $viewCountBeforeRollBack,
    ]);

    Date::setTestNow('2026-11-20 12:00:00');

    recordingService()->rollBackTo($recording, $created);

    $restored = freshRecording($recording)->recordableAs(TimestampedNote::class);

    expect($restored->name)->toBe('First title')
        ->and($restored->view_count)->toBe($viewCountBeforeRollBack)
        ->and($restored->updated_at?->toDateTimeString())->toBe('2026-11-20 12:00:00');
})
    ->with([
        'excluded columns differ' => 4,
        'excluded columns are equal' => 0,
    ]);

it('says so when the content of a recording has gone missing', function (): void {
    $recording = recordNote();

    Note::query()
        ->whereKey($recording->recordable_id)
        ->delete();

    freshRecording($recording)->recordableAs(Note::class);
})
    ->throws(LogicException::class, 'has lost its content');

it('fails when asked for the wrong content type', function (): void {
    recordNote()->recordableAs(Tag::class);
})
    ->throws(LogicException::class, 'not a ['.Tag::class.']');
