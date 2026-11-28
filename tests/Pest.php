<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Services\RecordingService;
use Haztakki\Recordings\Tests\CustomTablesTestCase;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\User;
use Haztakki\Recordings\Tests\TenantTestCase;
use Haztakki\Recordings\Tests\TestCase;
use Illuminate\Support\Facades\App;

pest()->extend(TestCase::class)
    ->in('Recordings');

pest()->extend(TenantTestCase::class)
    ->in('Tenancy');

pest()->extend(CustomTablesTestCase::class)
    ->in('CustomTables');

function recordingService(): RecordingService
{
    return App::make(RecordingService::class);
}

function createUser(string $name = 'Aino'): User
{
    return User::query()
        ->create([
            'name' => $name,
        ]);
}

function signIn(?User $user = null): User
{
    $user ??= createUser();

    test()->actingAs($user);

    return $user;
}

function recordNote(string $name = 'Plan', ?Recording $parent = null): Recording
{
    return recordingService()->record(new Note([
        'name' => $name,
    ]), $parent);
}

function freshRecording(Recording $recording): Recording
{
    return Recording::query()
        ->withoutTenant()
        ->withInactive()
        ->findOrFail($recording->getKey());
}

function noteOf(Recording $recording): Note
{
    return freshRecording($recording)->recordableAs(Note::class);
}

/**
 * @return list<RecordingAction>
 */
function actionsInHistoryOf(Recording $recording): array
{
    return $recording->events()
        ->withoutTenant()
        ->chronologically()
        ->get()
        ->map(fn (RecordingEvent $event): RecordingAction => $event->action)
        ->values()
        ->all();
}

function latestHistoryEntryOf(Recording $recording): RecordingEvent
{
    return $recording->events()
        ->withoutTenant()
        ->orderByDesc('id')
        ->firstOrFail();
}

function statusOf(Recording $recording): RecordingStatus
{
    return freshRecording($recording)->status;
}
