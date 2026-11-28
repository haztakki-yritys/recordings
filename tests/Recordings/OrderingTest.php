<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    signIn();
});

test('only recordings of one type under one parent can be placed together', function (): void {
    $first = recordNote('First', recordNote('One parent'));
    $second = recordNote('Second', recordNote('Another parent'));

    recordingService()->place([$first, $second], 0);
})
    ->throws(LogicException::class, 'Only recordings of one type under one parent can be placed together');

test('touching a recording marks it as recently active without any history', function (): void {
    Date::setTestNow('2026-11-20 09:00:00');

    $recording = recordNote();

    Date::setTestNow('2026-11-20 10:00:00');

    recordingService()->touch($recording->getKey(), Tag::class);

    expect(freshRecording($recording)->updated_at?->toDateTimeString())->toBe('2026-11-20 09:00:00');

    recordingService()->touch($recording->getKey(), Note::class);

    expect(freshRecording($recording)->updated_at?->toDateTimeString())->toBe('2026-11-20 10:00:00')
        ->and(actionsInHistoryOf($recording))->toBe([RecordingAction::Created]);
});

test('an archived recording cannot be placed', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    recordingService()->archive($second);

    recordingService()->place([$first, freshRecording($second)], 0);
})
    ->throws(LogicException::class, 'Archived recordings cannot change');

test('every recording being placed must be saved first', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    $second->creator_id = null;

    recordingService()->place([$first, $second], 0);
})
    ->throws(LogicException::class, 'unsaved changes');

test('top-level positions are read under a lock when tenancy is off', function (): void {
    recordNote('Oldest');

    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    recordNote('Newest');

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'is null') && str_contains(strtolower($sql), 'for update')))->toBeTrue();
})
    ->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no row locks.');
