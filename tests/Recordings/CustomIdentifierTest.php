<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Rules\RecordingRules;
use Haztakki\Recordings\Tests\Fixtures\CarriesRecordings;
use Haztakki\Recordings\Tests\Fixtures\CustomUlidIdentifier;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->user = signIn();

    Config::set('haztakki-recordings.identifier', CustomUlidIdentifier::class);
});

it('fills the column of a custom identifier on every recording and history entry', function (): void {
    $recording = recordNote();
    $entry = latestHistoryEntryOf($recording);

    expect(Str::isUlid($recording->ulid))->toBeTrue()
        ->and($recording->identifier())->toBe($recording->ulid)
        ->and(Str::isUlid($entry->ulid))->toBeTrue()
        ->and($entry->identifier())->toBe($entry->ulid)
        ->and($recording->ulid)->not->toBe($entry->ulid);
});

it('finds a recording and a history entry on a route by their ulid, and nothing else', function (string $value): void {
    Route::middleware(SubstituteBindings::class)
        ->get('/recordings-test/notes/{note}', fn (Recording $note): string => 'note '.$note->getKey())
        ->name('recordings-test.notes.show');

    Route::middleware(SubstituteBindings::class)
        ->get('/recordings-test/entries/{entry}', fn (RecordingEvent $entry): string => 'entry '.$entry->getKey())
        ->name('recordings-test.entries.show');

    $recording = recordNote();
    $entry = latestHistoryEntryOf($recording);

    $this->get(URL::route('recordings-test.notes.show', $recording))
        ->assertOk()
        ->assertSee('note '.$recording->getKey());

    $this->get(URL::route('recordings-test.entries.show', $entry))
        ->assertOk()
        ->assertSee('entry '.$entry->getKey());

    $this->get(URL::route('recordings-test.notes.show', $value === 'key' ? $recording->getKey() : $value))
        ->assertNotFound();
})
    ->with([
        'its key' => ['key'],
        'a ulid of nothing' => [(string) Str::ulid()],
        'something that is not a ulid' => ['nonsense'],
    ]);

it('restores and deletes forever from the Recycle Bin by a custom identifier', function (): void {
    $recycleBin = registerNotesInRecycleBin($this->user);

    $restored = recordNote('Restored');
    $deleted = recordNote('Deleted');
    $kept = recordNote('Kept');

    foreach ([$restored, $deleted, $kept] as $recording) {
        recordingService()->archive($recording);
    }

    expect($recycleBin->restore(allowedInRecycleBin($this->user, [$restored->ulid, $restored->getKey(), 'nonsense'], 'restore')))->toBe(1)
        ->and($recycleBin->deleteForever(allowedInRecycleBin($this->user, [$deleted->ulid, (string) $kept->getKey()], 'forceDelete')))->toBe(1)
        ->and(freshRecording($restored)->isActive())->toBeTrue()
        ->and(freshRecording($deleted)->isDiscarded())->toBeTrue()
        ->and(freshRecording($kept)->isArchived())->toBeTrue();
});

it('carries recordings in a queued job by a custom identifier, and gets them back whole', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    recordingService()->archive($second);

    $listed = Recordings::recordings()
        ->withInactive()
        ->with('recordable')
        ->whereKey([$second->getKey(), $first->getKey()])
        ->orderByDesc('id')
        ->get();

    $job = new CarriesRecordings(freshRecording($second), $listed);

    expect($job->__serialize()['recording']->id)->toBe($second->ulid);

    $restored = unserialize(serialize($job));

    expect($restored->recording->is($second))->toBeTrue()
        ->and($restored->recordings->modelKeys())->toBe([$second->getKey(), $first->getKey()])
        ->and($restored->recordings->first()->relationLoaded('recordable'))->toBeTrue();
});

it('turns history entries back into keys by a custom identifier', function (): void {
    $entry = latestHistoryEntryOf(recordNote());

    $found = Recordings::recordingEvents()
        ->whereIdentifier($entry->ulid)
        ->sole();

    expect(Recordings::recordingEventModel()::keysFromIdentifiers([$entry->ulid, 'nonsense', $entry->getKey()]))->toBe([$entry->getKey()])
        ->and($found->is($entry))->toBeTrue();
});

it('accepts a custom identifier, and nothing else, in the exists rule', function (): void {
    $recording = recordNote();

    $passes = fn (mixed $value): bool => Validator::make(
        ['note' => $value],
        ['note' => [RecordingRules::exists(Note::class)]],
    )->passes();

    expect($passes($recording->ulid))->toBeTrue()
        ->and($passes((string) $recording->getKey()))->toBeFalse()
        ->and($passes('nonsense'))->toBeFalse();
});
