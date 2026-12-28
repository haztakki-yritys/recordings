<?php

declare(strict_types=1);

use Haztakki\Recordings\Identifiers\KeyIdentifier;
use Haztakki\Recordings\Identifiers\SqidIdentifier;
use Haztakki\Recordings\Identifiers\UlidIdentifier;
use Haztakki\Recordings\Identifiers\UuidIdentifier;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tests\Fixtures\CarriesRecordings;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Support\Facades\Config;

beforeEach(function (): void {
    signIn();
});

it('queues a recording by the configured identifier', function (string $identifier, string $attribute): void {
    skipWhenMadeFromIntegerKeys($identifier);

    Config::set('haztakki-recordings.identifier', $identifier);

    $recording = recordNote();

    expect($recording->getQueueableId())->toBe((string) $recording->getAttribute($attribute));
})
    ->with([
        'key' => [KeyIdentifier::class, 'id'],
        'uuid' => [UuidIdentifier::class, 'uuid'],
        'ulid' => [UlidIdentifier::class, 'ulid'],
        'sqid' => [SqidIdentifier::class, 'sqid'],
    ]);

it('brings queued recordings back whole, archived ones included', function (string $identifier): void {
    skipWhenMadeFromIntegerKeys($identifier);

    Config::set('haztakki-recordings.identifier', $identifier);

    $first = recordNote('First');
    $second = recordNote('Second');

    recordingService()->archive($second);

    $listed = Recordings::recordings()
        ->withInactive()
        ->with('recordable')
        ->whereKey([$second->getKey(), $first->getKey()])
        ->orderByDesc('id')
        ->get();

    $restored = unserialize(serialize(new CarriesRecordings(freshRecording($second), $listed)));

    expect($restored->recording->is($second))->toBeTrue()
        ->and($restored->recording->recordableAs(Note::class)->name)->toBe('Second')
        ->and($restored->recordings->modelKeys())->toBe([$second->getKey(), $first->getKey()])
        ->and($restored->recordings->first()->relationLoaded('recordable'))->toBeTrue();
})
    ->with([KeyIdentifier::class, UuidIdentifier::class, UlidIdentifier::class, SqidIdentifier::class]);
