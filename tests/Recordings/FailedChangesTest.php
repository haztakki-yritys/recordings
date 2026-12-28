<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    signIn();
});

// A creator whose row does not exist, so the history insert fails on its
// foreign key after everything before it has run.
function userWhoDoesNotExist(): User
{
    return (new User)->forceFill([
        'id' => unusedKey(),
    ]);
}

it('leaves the content as it was after a failed record, so it can be tried again', function (): void {
    $note = new Note([
        'name' => 'Plan',
    ]);

    expect(fn () => recordingService()->recordAs(userWhoDoesNotExist(), fn (): Recording => recordingService()->record($note)))
        ->toThrow(QueryException::class);

    $savedNotes = Note::query()
        ->count();

    expect($note->exists)->toBeFalse()
        ->and($note->getKey())->toBeNull()
        ->and($note->isDirty('name'))->toBeTrue()
        ->and($note->getOriginal())->toBe([])
        ->and($savedNotes)->toBe(0)
        ->and(recordingService()->record($note)->exists)->toBeTrue();
});

it('leaves the recording pointing at its committed version after a failed revision', function (): void {
    $recording = recordNote();
    $firstVersionKey = $recording->recordable_id;

    expect(fn () => recordingService()->recordAs(userWhoDoesNotExist(), fn () => recordingService()->revise($recording, [
        'name' => 'Changed',
    ])))->toThrow(QueryException::class);

    $versionCount = Note::query()
        ->count();

    expect($recording->recordable_id)->toBe($firstVersionKey)
        ->and(freshRecording($recording)->recordable_id)->toBe($firstVersionKey)
        ->and($versionCount)->toBe(1);
});

it('changes nothing when a revision is refused for want of a creator', function (): void {
    $recording = recordNote();
    $firstVersionKey = $recording->recordable_id;

    signOut();

    expect(fn () => recordingService()->revise($recording, [
        'name' => 'Changed',
    ]))->toThrow(LogicException::class, 'Nobody is set to record this change');

    $versionCount = Note::query()
        ->count();

    expect(freshRecording($recording)->recordable_id)->toBe($firstVersionKey)
        ->and($versionCount)->toBe(1);
});

it('leaves everything as it was after a failed status change', function (string $change): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    if ($change !== 'archive') {
        recordingService()->archive($parent);
    }

    $statusBefore = $parent->status;

    expect(fn () => recordingService()->recordAs(userWhoDoesNotExist(), fn () => match ($change) {
        'archive' => recordingService()->archive($parent),
        'restore' => recordingService()->restore($parent),
        'discard' => recordingService()->discard($parent),
    }))->toThrow(QueryException::class);

    expect($parent->status)->toBe($statusBefore)
        ->and(statusOf($parent))->toBe($statusBefore)
        ->and(statusOf($child))->toBe($statusBefore);
})
    ->with([
        'archive',
        'restore',
        'discard',
    ]);

it('keeps the loaded content and parent of a listed recording after a failed change', function (): void {
    $parent = recordNote('Parent');

    recordNote('First', $parent);
    recordNote('Second', $parent);

    $listed = Recordings::recordings()
        ->where('parent_id', $parent->getKey())
        ->orderBy('id')
        ->with([
            'recordable',
            'parent',
        ])
        ->get()
        ->firstOrFail();

    expect(fn () => recordingService()->recordAs(userWhoDoesNotExist(), fn () => recordingService()->revise($listed, [
        'name' => 'Changed',
    ])))->toThrow(QueryException::class);

    expect($listed->recordableAs(Note::class)->name)->toBe('First')
        ->and($listed->parent?->is($parent))->toBeTrue();
});

it('keeps the content saved when something fails after the record is committed', function (): void {
    $note = new Note([
        'name' => 'Plan',
    ]);

    Event::listen('eloquent.created: '.Note::class, function (): void {
        DB::afterCommit(fn (): never => throw new RuntimeException('After commit'));
    });

    expect(fn () => recordingService()->record($note))
        ->toThrow(RuntimeException::class, 'After commit');

    Event::forget('eloquent.created: '.Note::class);

    $savedNotes = Note::query()
        ->whereKey($note->getKey())
        ->count();

    expect($note->exists)->toBeTrue()
        ->and($savedNotes)->toBe(1);
});
