<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->user = signIn();
});

it('refuses to let two recordings point at the same content row', function (): void {
    $recording = recordNote();

    Recording::allowWrites(fn (): Recording => Recordings::recordings()
        ->create([
            'recordable_type' => $recording->recordable_type,
            'recordable_id' => $recording->recordable_id,
            'status' => RecordingStatus::Active,
            'creator_id' => $this->user->getKey(),
        ]));
})
    ->throws(UniqueConstraintViolationException::class);

it('creates content rows only through the service', function (): void {
    Note::query()
        ->create([
            'name' => 'Orphan',
        ]);
})
    ->throws(LogicException::class, 'rows only change through RecordingService');

it('changes excluded columns and keys of content rows only through the service', function (string $column, int $value): void {
    recordNote()
        ->recordableAs(Note::class)
        ->update([
            $column => $value,
        ]);
})
    ->with([
        'a column excluded from history' => ['view_count', 5],
        'its key' => ['id', 999],
    ])
    ->throws(LogicException::class, 'rows only change through RecordingService');

it('changes a recording only through the service, apart from its position', function (string $column): void {
    $recording = recordNote();
    $other = recordNote('Other');

    $values = [
        'recordable_type' => 'something_else',
        'recordable_id' => 999,
        'parent_id' => $other->getKey(),
        'root_id' => $other->getKey(),
        'archived_root_id' => $recording->getKey(),
        'archived_at' => Date::now(),
        'discarded_at' => Date::now(),
        'uuid' => '00000000-0000-0000-0000-000000000000',
        'creator_id' => createUser('Ville')->getKey(),
    ];

    $recording->update([
        $column => $values[$column],
    ]);
})
    ->with([
        'recordable_type',
        'recordable_id',
        'parent_id',
        'root_id',
        'archived_root_id',
        'archived_at',
        'discarded_at',
        'uuid',
        'creator_id',
    ])
    ->throws(LogicException::class, 'only changes through RecordingService, apart from its position');

it('refuses to change or delete history entries', function (string $change): void {
    $created = latestHistoryEntryOf(recordNote());

    match ($change) {
        'change' => $created->update([
            'recordable_id' => 12345,
        ]),
        'delete' => $created->delete(),
    };
})
    ->with([
        'change',
        'delete',
    ])
    ->throws(LogicException::class, 'History entries');

it("refuses to remove a recording with history behind the purge's back", function (): void {
    $recording = recordNote();

    expect(fn () => DB::transaction(fn () => Recordings::recordings()
        ->whereKey($recording->getKey())
        ->delete()))->toThrow(QueryException::class)
        ->and(freshRecording($recording)->exists)->toBeTrue();
});

it('refuses a recording with unsaved changes', function (string $change): void {
    $recording = recordNote();

    $recording->position = 9;

    match ($change) {
        'revise' => recordingService()->revise($recording, [
            'name' => 'Changed',
        ]),
        'archive' => recordingService()->archive($recording),
        'move' => recordingService()->move($recording, null),
    };
})
    ->with([
        'revise',
        'archive',
        'move',
    ])
    ->throws(LogicException::class, 'unsaved changes first');

it('refuses a parent with unsaved changes', function (string $change): void {
    $parent = recordNote('Parent');

    $parent->position = 3;

    match ($change) {
        'record' => recordNote('Too soon', $parent),
        'move' => recordingService()->move(recordNote('Elsewhere'), $parent),
    };
})
    ->with([
        'record',
        'move',
    ])
    ->throws(LogicException::class, 'unsaved changes first');

it("writes the package's own rows when mass assignment is guarded", function (): void {
    Model::reguard();

    $note = (new Note)->forceFill([
        'name' => 'Plan',
    ]);

    $recording = recordingService()->record($note);
    $first = recordingService()->record((new Note)->forceFill(['name' => 'First']), $recording);
    $second = recordingService()->record((new Note)->forceFill(['name' => 'Second']), $recording);

    recordingService()->place([$second], position: 0);
    recordingService()->archive($recording);

    expect(freshRecording($first)->position)->toBe(1)
        ->and(statusOf($recording))->toBe(RecordingStatus::Archived)
        ->and(actionsInHistoryOf($recording))->toBe([RecordingAction::Created, RecordingAction::Archived]);
});
