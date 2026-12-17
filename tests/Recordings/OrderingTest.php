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

it('places together only recordings of one type under one parent', function (): void {
    $first = recordNote('First', recordNote('One parent'));
    $second = recordNote('Second', recordNote('Another parent'));

    recordingService()->place([$first, $second], 0);
})
    ->throws(LogicException::class, 'Only recordings of one type under one parent can be placed together');

it('marks a touched recording as recently active without any history', function (): void {
    Date::setTestNow('2026-11-20 09:00:00');

    $recording = recordNote();

    Date::setTestNow('2026-11-20 10:00:00');

    recordingService()->touch($recording->getKey(), Tag::class);

    expect(freshRecording($recording)->updated_at?->toDateTimeString())->toBe('2026-11-20 09:00:00');

    recordingService()->touch($recording->getKey(), Note::class);

    expect(freshRecording($recording)->updated_at?->toDateTimeString())->toBe('2026-11-20 10:00:00')
        ->and(actionsInHistoryOf($recording))->toBe([RecordingAction::Created]);
});

it('refuses to place an archived recording', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    recordingService()->archive($second);

    recordingService()->place([$first, freshRecording($second)], 0);
})
    ->throws(LogicException::class, 'Archived recordings cannot change');

it('requires every recording being placed to be saved first', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    $second->creator_id = null;

    recordingService()->place([$first, $second], 0);
})
    ->throws(LogicException::class, 'unsaved changes');

it('reads top-level positions under a lock when tenancy is off', function (): void {
    recordNote('Oldest');

    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    recordNote('Newest');

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'is null') && str_contains(strtolower($sql), 'for update')))->toBeTrue();
})
    ->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no row locks.');
