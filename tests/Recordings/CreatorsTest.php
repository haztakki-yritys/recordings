<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Tests\Fixtures\RecordsNoteInJob;
use Illuminate\Database\Eloquent\Model;

beforeEach(function (): void {
    RecordsNoteInJob::$creatorKey = null;
});

test('a job dispatched inside recordAs records as that person', function (): void {
    $creator = createUser('Kaisa');

    recordingService()->recordAs($creator, function (): void {
        RecordsNoteInJob::dispatch();
    });

    expect(RecordsNoteInJob::$creatorKey)->toBe($creator->getKey());
});

test('a nested recordAs hands back to the outer person', function (): void {
    $outer = createUser('Kaisa');
    $inner = createUser('Ville');

    $recording = recordingService()->recordAs($outer, function () use ($inner): Recording {
        recordingService()->recordAs($inner, fn (): Recording => recordNote('Inner'));

        return recordNote('Outer again');
    });

    expect($recording->creator_id)->toBe($outer->getKey());
});

test('recordAs hands back even when its callback fails', function (): void {
    $outer = createUser('Kaisa');
    $inner = createUser('Ville');

    $recording = recordingService()->recordAs($outer, function () use ($inner): Recording {
        try {
            recordingService()->recordAs($inner, fn (): never => throw new RuntimeException('Inner failure'));
        } catch (RuntimeException) {
        }

        return recordNote('After the failure');
    });

    expect($recording->creator_id)->toBe($outer->getKey());
});

test('recordAs only applies inside its callback', function (): void {
    recordingService()->recordAs(createUser('Kaisa'), fn (): Recording => recordNote('Inside'));

    recordNote('Outside');
})
    ->throws(LogicException::class, 'Nobody is set to record this change');

test('deleting a person keeps what they recorded', function (): void {
    $user = signIn(createUser('Kaisa'));

    $recording = recordNote();

    $user->delete();

    $entry = RecordingEvent::query()
        ->where('recording_id', $recording->getKey())
        ->sole();

    expect(freshRecording($recording)->creator_id)->toBeNull()
        ->and($entry->creator_id)->toBeNull();
});

test('recordAsSystem inside recordAs credits nobody, then hands back', function (): void {
    $person = createUser('Kaisa');

    [$bySystem, $byPerson] = recordingService()->recordAs($person, fn (): array => [
        recordingService()->recordAsSystem(fn (): Recording => recordNote('By the app')),
        recordNote('By the person'),
    ]);

    expect($bySystem->creator_id)->toBeNull()
        ->and($byPerson->creator_id)->toBe($person->getKey());
});

test('a person without an integer key is refused as the creator', function (): void {
    $person = new class extends Model
    {
        public $incrementing = false;

        protected $keyType = 'string';
    };

    $person->setAttribute('id', 'b5d0c3e4');

    recordingService()->recordAs($person, fn (): Recording => recordNote());
})
    ->throws(LogicException::class, 'integer keys');
