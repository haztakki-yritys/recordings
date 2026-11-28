<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Rules\RecordingRules;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

beforeEach(function (): void {
    signIn();
});

test('every recording gets a uuid of its own', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    expect($first->uuid)->toBeUuid()
        ->and($second->uuid)->toBeUuid()
        ->and($first->uuid)->not->toBe($second->uuid);
});

test('a recording given a uuid keeps it', function (): void {
    $uuid = (string) Str::uuid();

    $recording = Recording::allowWrites(fn (): Recording => Recording::query()
        ->create([
            'uuid' => $uuid,
            'recordable_type' => (new Note)->getMorphClass(),
            'recordable_id' => 999999,
            'status' => RecordingStatus::Active,
        ]));

    expect($recording->uuid)->toBe($uuid);
});

test('a recording knows its content type', function (): void {
    $recording = recordNote();

    expect($recording->isA(Note::class))->toBeTrue()
        ->and($recording->isA(Tag::class))->toBeFalse();
});

test('recordings use their id outside the app by default', function (): void {
    $recording = recordNote();

    expect($recording->identifier())->toBe($recording->getKey())
        ->and($recording->getRouteKey())->toBe($recording->getKey())
        ->and($recording->getQueueableId())->toBe($recording->getKey())
        ->and($recording->toArray())->not->toHaveKey('sqid');
});

test('a route binds a recording by the configured identifier only', function (string $identifier, string $other): void {
    Config::set('haztakki-recordings.identifier', $identifier);

    Route::middleware(SubstituteBindings::class)
        ->get('/recordings-test/notes/{note}', fn (Recording $note): string => $note->uuid);

    $recording = recordNote();

    $this->get('/recordings-test/notes/'.$recording->identifier())
        ->assertOk()
        ->assertSee($recording->uuid);

    $this->get('/recordings-test/notes/'.$recording->getAttribute($other))
        ->assertNotFound();
})
    ->with([
        'uuid' => ['uuid', 'id'],
        'sqid' => ['sqid', 'id'],
        'id' => ['id', 'uuid'],
    ]);

test('the sqid is shown in arrays only when it is the identifier', function (): void {
    Config::set('haztakki-recordings.identifier', 'sqid');

    $recording = recordNote();

    expect($recording->toArray())->toHaveKey('sqid', $recording->sqid)
        ->and($recording->identifier())->toBe($recording->sqid);
});

test('identifiers turn back into keys, whichever is configured', function (string $identifier): void {
    Config::set('haztakki-recordings.identifier', $identifier);

    $first = recordNote('First');
    $second = recordNote('Second');

    $keys = Recording::keysFromIdentifiers([$second->identifier(), $first->identifier(), 'nonsense']);

    sort($keys);

    expect($keys)->toBe([$first->getKey(), $second->getKey()]);
})
    ->with(['id', 'uuid', 'sqid']);

test('history entries use the configured identifier too', function (string $identifier): void {
    Config::set('haztakki-recordings.identifier', $identifier);

    $entry = latestHistoryEntryOf(recordNote());

    expect($entry->uuid)->toBeUuid()
        ->and($entry->getRouteKey())->toBe($entry->identifier())
        ->and(RecordingEvent::keysFromIdentifiers([$entry->identifier()]))->toBe([$entry->getKey()]);
})
    ->with(['id', 'uuid', 'sqid']);

test('an unknown identifier is refused', function (): void {
    Config::set('haztakki-recordings.identifier', 'slug');

    recordNote()->identifier();
})
    ->throws(LogicException::class, 'must be id, uuid or sqid');

test('the exists rule takes the configured identifier, and nothing else', function (string $identifier, string $other): void {
    Config::set('haztakki-recordings.identifier', $identifier);

    $recording = recordNote();

    $passes = fn (mixed $value): bool => Validator::make(
        ['note' => $value],
        ['note' => [RecordingRules::exists(Note::class)]],
    )->passes();

    expect($passes($recording->identifier()))->toBeTrue()
        ->and($passes((string) $recording->getAttribute($other)))->toBeFalse()
        ->and($passes('nonsense'))->toBeFalse()
        ->and($passes(['not', 'a', 'value']))->toBeFalse();
})
    ->with([
        'uuid' => ['uuid', 'id'],
        'sqid' => ['sqid', 'uuid'],
        'id' => ['id', 'uuid'],
    ]);
