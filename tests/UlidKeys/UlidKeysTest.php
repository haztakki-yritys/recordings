<?php

declare(strict_types=1);

use Haztakki\Recordings\Identifiers\SqidIdentifier;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Rules\ExistingRecording;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->user = signIn();
});

it('gives recordings and their history ULIDs', function (): void {
    $recording = recordNote();
    $entry = latestHistoryEntryOf($recording);

    foreach ([$recording->getKey(), $recording->recordable_id, $recording->creator_id, $entry->getKey(), $entry->recording_id] as $key) {
        expect($key)->toBeString()
            ->and(Str::isUlid($key))->toBeTrue();
    }
});

it('keeps history in order when changes happen at the same moment', function (): void {
    $this->freezeTime();

    $recording = recordNote('Version 0');

    foreach (range(1, 40) as $number) {
        recordingService()->revise($recording, ['name' => "Version {$number}"]);
    }

    $names = $recording->events()
        ->chronologically()
        ->get()
        ->map(fn (RecordingEvent $event): string => Note::query()->findOrFail($event->recordable_id)->name)
        ->all();

    expect($names)->toBe(array_map(fn (int $number): string => "Version {$number}", range(0, 40)));
});

it('finds a recording by its key in either case', function (): void {
    $recording = recordNote();

    expect(Recordings::recordingModel()::keysFromIdentifiers([Str::upper($recording->getKey())]))->toBe([$recording->getKey()])
        ->and($recording->identifier())->toBe($recording->getKey());
});

it('matches nothing when the identifier is not a ULID', function (mixed $identifier): void {
    recordNote();

    expect(Recordings::recordingModel()::keysFromIdentifiers([$identifier]))->toBe([]);
})
    ->with([42, '42', 'nonsense', null]);

it('refuses content with an integer key', function (): void {
    recordingService()->record(new class(['name' => 'Plan']) extends Note
    {
        protected $table = 'notes';

        public static function booted(): void
        {
            self::creating(fn (Model $model) => $model->setAttribute('id', 42));
        }

        public function uniqueIds(): array
        {
            return [];
        }
    });
})
    ->throws(LogicException::class, 'must have the same type of key as');

it('refuses identifiers made from integer keys', function (): void {
    Config::set('haztakki-recordings.identifier', SqidIdentifier::class);

    recordNote();
})
    ->throws(LogicException::class, 'SqidIdentifier is made from integer keys');

it('finds a recording from a route, and nothing for another value', function (): void {
    $recording = recordNote();

    $model = Recordings::recordingModel()::make();

    expect($model->resolveRouteBinding($recording->getKey())?->is($recording))->toBeTrue()
        ->and($model->resolveRouteBinding('nonsense'))->toBeNull();
});

it('accepts a recording\'s key in the exists rule', function (): void {
    $recording = recordNote();

    expect(Validator::make(['recording' => $recording->getKey()], ['recording' => new ExistingRecording(Note::class)])->passes())->toBeTrue()
        ->and(Validator::make(['recording' => unusedKey()], ['recording' => new ExistingRecording(Note::class)])->passes())->toBeFalse();
});
