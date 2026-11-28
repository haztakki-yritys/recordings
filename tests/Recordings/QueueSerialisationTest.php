<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Tests\Fixtures\CarriesRecordings;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Support\Facades\Config;

beforeEach(function (): void {
    signIn();
});

test('a recording is queued by the configured identifier', function (string $identifier): void {
    Config::set('haztakki-recordings.identifier', $identifier);

    $recording = recordNote();

    expect($recording->getQueueableId())->toBe($recording->getAttribute($identifier));
})
    ->with(['id', 'uuid', 'sqid']);

test('queued recordings come back whole, archived ones included', function (string $identifier): void {
    Config::set('haztakki-recordings.identifier', $identifier);

    $first = recordNote('First');
    $second = recordNote('Second');

    recordingService()->archive($second);

    $listed = Recording::query()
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
    ->with(['id', 'uuid', 'sqid']);
