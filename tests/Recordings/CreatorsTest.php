<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tests\Fixtures\RecordsNoteInJob;
use Haztakki\Recordings\Tests\Fixtures\TestKeys;
use Illuminate\Database\Eloquent\Model;

beforeEach(function (): void {
    RecordsNoteInJob::$creatorKey = null;
});

it('records as the person when a job is dispatched inside recordAs', function (): void {
    $creator = createUser('Kaisa');

    recordingService()->recordAs($creator, function (): void {
        RecordsNoteInJob::dispatch();
    });

    expect(RecordsNoteInJob::$creatorKey)->toBe($creator->getKey());
});

it('hands back to the outer person after a nested recordAs', function (): void {
    $outer = createUser('Kaisa');
    $inner = createUser('Ville');

    $recording = recordingService()->recordAs($outer, function () use ($inner): Recording {
        recordingService()->recordAs($inner, fn (): Recording => recordNote('Inner'));

        return recordNote('Outer again');
    });

    expect($recording->creator_id)->toBe($outer->getKey());
});

it('hands back from recordAs even when its callback fails', function (): void {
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

it('applies recordAs only inside its callback', function (): void {
    recordingService()->recordAs(createUser('Kaisa'), fn (): Recording => recordNote('Inside'));

    recordNote('Outside');
})
    ->throws(LogicException::class, 'Nobody is set to record this change');

it('keeps what a person recorded when they are deleted', function (): void {
    $user = signIn(createUser('Kaisa'));

    $recording = recordNote();

    $user->delete();

    $entry = Recordings::recordingEvents()
        ->where('recording_id', $recording->getKey())
        ->sole();

    expect(freshRecording($recording)->creator_id)->toBeNull()
        ->and($entry->creator_id)->toBeNull();
});

it('credits nobody through recordAsSystem inside recordAs, then hands back', function (): void {
    $person = createUser('Kaisa');

    [$bySystem, $byPerson] = recordingService()->recordAs($person, fn (): array => [
        recordingService()->recordAsSystem(fn (): Recording => recordNote('By the app')),
        recordNote('By the person'),
    ]);

    expect($bySystem->creator_id)->toBeNull()
        ->and($byPerson->creator_id)->toBe($person->getKey());
});

it('refuses a creator whose key is of another type than the user model', function (): void {
    $person = new class extends Model
    {
        public $incrementing = false;

        public function getKeyType(): string
        {
            return TestKeys::$areUlids ? 'int' : 'string';
        }
    };

    $person->setAttribute('id', TestKeys::$areUlids ? 42 : 'b5d0c3e4');

    recordingService()->recordAs($person, fn (): Recording => recordNote());
})
    ->throws(LogicException::class, 'the same type of key');

it('does not credit a signed-in person without recordAs', function (): void {
    signOut();

    test()->actingAs(createUser('Kaisa'));

    recordNote();
})
    ->throws(LogicException::class, 'Nobody is set to record this change');

it('credits the person for the rest of the request when recordAs has no callback', function (): void {
    signOut();

    $person = createUser('Kaisa');

    recordingService()->recordAs($person);

    $first = recordNote('First');
    $second = recordNote('Second');

    expect(latestHistoryEntryOf($first)->creator_id)->toBe($person->getKey())
        ->and(latestHistoryEntryOf($second)->creator_id)->toBe($person->getKey());
});
