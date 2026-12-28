<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Identifiers\KeyIdentifier;
use Haztakki\Recordings\Identifiers\SqidIdentifier;
use Haztakki\Recordings\Identifiers\UlidIdentifier;
use Haztakki\Recordings\Identifiers\UuidIdentifier;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Rules\RecordingRules;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

beforeEach(function (): void {
    signIn();
});

it('fills a column identifier on every recording and history entry', function (string $identifier, string $column, Closure $isValid): void {
    Config::set('haztakki-recordings.identifier', $identifier);

    $first = recordNote('First');
    $second = recordNote('Second');

    expect($isValid($first->getAttribute($column)))->toBeTrue()
        ->and($isValid(latestHistoryEntryOf($first)->getAttribute($column)))->toBeTrue()
        ->and($first->getAttribute($column))->not->toBe($second->getAttribute($column))
        ->and($first->identifier())->toBe($first->getAttribute($column));
})
    ->with([
        'uuid' => [UuidIdentifier::class, 'uuid', Str::isUuid(...)],
        'ulid' => [UlidIdentifier::class, 'ulid', Str::isUlid(...)],
    ]);

it('stores nothing for the key and sqid identifiers', function (string $identifier): void {
    skipWhenMadeFromIntegerKeys($identifier);

    Config::set('haztakki-recordings.identifier', $identifier);

    $recording = recordNote();

    expect($recording->uuid)->toBeNull()
        ->and($recording->ulid)->toBeNull();
})
    ->with([KeyIdentifier::class, SqidIdentifier::class]);

it('keeps the uuid a recording is given', function (): void {
    Config::set('haztakki-recordings.identifier', UuidIdentifier::class);

    $uuid = (string) Str::uuid();

    $recording = Recording::allowWrites(fn (): Recording => Recordings::recordings()
        ->create([
            'uuid' => $uuid,
            'recordable_type' => (new Note)->getMorphClass(),
            'recordable_id' => unusedKey(),
            'status' => RecordingStatus::Active,
        ]));

    expect($recording->uuid)->toBe($uuid);
});

it('knows the content type of a recording', function (): void {
    $recording = recordNote();

    expect($recording->isA(Note::class))->toBeTrue()
        ->and($recording->isA(Tag::class))->toBeFalse();
});

it('uses a ulid for recordings outside the application by default', function (): void {
    $recording = recordNote();

    expect(Str::isUlid($recording->identifier()))->toBeTrue()
        ->and($recording->identifier())->toBe($recording->ulid)
        ->and($recording->getRouteKey())->toBe($recording->ulid)
        ->and($recording->getQueueableId())->toBe($recording->ulid)
        ->and($recording->toArray())->not->toHaveKey('sqid');
});

it('binds a recording to a route by the configured identifier only', function (string $identifier, string $other): void {
    skipWhenMadeFromIntegerKeys($identifier, $other);

    Config::set('haztakki-recordings.identifier', $identifier);

    Route::middleware(SubstituteBindings::class)
        ->get('/recordings-test/notes/{note}', fn (Recording $note): string => 'note '.$note->getKey())
        ->name('recordings-test.notes.show');

    $recording = recordNote();

    $this->get(URL::route('recordings-test.notes.show', $recording))
        ->assertOk()
        ->assertSee('note '.$recording->getKey());

    $this->get(URL::route('recordings-test.notes.show', $recording->getAttribute($other)))
        ->assertNotFound();
})
    ->with([
        'uuid' => [UuidIdentifier::class, 'id'],
        'ulid' => [UlidIdentifier::class, 'id'],
        'sqid' => [SqidIdentifier::class, 'id'],
        'key' => [KeyIdentifier::class, 'sqid'],
    ]);

it('shows the sqid in arrays only when it is the identifier', function (): void {
    skipWhenMadeFromIntegerKeys(SqidIdentifier::class);

    Config::set('haztakki-recordings.identifier', SqidIdentifier::class);

    $recording = recordNote();

    expect($recording->toArray())->toHaveKey('sqid', $recording->sqid)
        ->and($recording->identifier())->toBe($recording->sqid);
});

it('turns identifiers back into keys, whichever is configured', function (string $identifier): void {
    skipWhenMadeFromIntegerKeys($identifier);

    Config::set('haztakki-recordings.identifier', $identifier);

    $first = recordNote('First');
    $second = recordNote('Second');

    $keys = Recordings::recordingModel()::keysFromIdentifiers([$second->identifier(), $first->identifier(), 'nonsense']);

    sort($keys);

    expect($keys)->toBe([$first->getKey(), $second->getKey()]);
})
    ->with([KeyIdentifier::class, UuidIdentifier::class, UlidIdentifier::class, SqidIdentifier::class]);

it('uses the configured identifier for history entries too', function (string $identifier): void {
    skipWhenMadeFromIntegerKeys($identifier);

    Config::set('haztakki-recordings.identifier', $identifier);

    $entry = latestHistoryEntryOf(recordNote());

    expect($entry->getRouteKey())->toBe($entry->identifier())
        ->and(Recordings::recordingEventModel()::keysFromIdentifiers([$entry->identifier()]))->toBe([$entry->getKey()]);
})
    ->with([KeyIdentifier::class, UuidIdentifier::class, UlidIdentifier::class, SqidIdentifier::class]);

it('refuses an identifier that is not an Identifier class', function (mixed $identifier): void {
    Config::set('haztakki-recordings.identifier', $identifier);

    recordNote()->identifier();
})
    ->with([
        'a name from before identifier classes' => ['uuid'],
        'a class that is not an identifier' => [Recording::class],
        'an unknown name' => ['slug'],
    ])
    ->throws(LogicException::class, 'must be a class that implements');

it('accepts the configured identifier, and nothing else, in the exists rule', function (string $identifier, string $other): void {
    skipWhenMadeFromIntegerKeys($identifier, $other);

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
        'uuid' => [UuidIdentifier::class, 'id'],
        'ulid' => [UlidIdentifier::class, 'id'],
        'sqid' => [SqidIdentifier::class, 'id'],
        'key' => [KeyIdentifier::class, 'sqid'],
    ]);

it('makes no model to read a key it has read before', function (): void {
    $person = new class extends Model
    {
        public static int $made = 0;

        public function __construct(array $attributes = [])
        {
            self::$made++;

            parent::__construct($attributes);
        }
    };

    $person::$made = 0;

    foreach (range(1, 3) as $key) {
        Recordings::keyOf($person::class, $key);
    }

    expect($person::$made)->toBe(1);
});
