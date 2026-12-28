<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Identifiers\SqidIdentifier;
use Haztakki\Recordings\Links\RecordingLink;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Services\RecordingLinkService;
use Haztakki\Recordings\Services\RecordingPurgeService;
use Haztakki\Recordings\Services\RecordingService;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tests\CustomTablesTestCase;
use Haztakki\Recordings\Tests\Fixtures\CurrentTeam;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Haztakki\Recordings\Tests\Fixtures\Team;
use Haztakki\Recordings\Tests\Fixtures\TestKeys;
use Haztakki\Recordings\Tests\Fixtures\User;
use Haztakki\Recordings\Tests\TenantTestCase;
use Haztakki\Recordings\Tests\TestCase;
use Haztakki\Recordings\Tests\UlidKeyTestCase;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

pest()->extend(TestCase::class)
    ->in('Recordings');

pest()->extend(TenantTestCase::class)
    ->in('Tenancy');

pest()->extend(CustomTablesTestCase::class)
    ->in('CustomTables');

pest()->extend(UlidKeyTestCase::class)
    ->in('UlidKeys');

function recordingService(): RecordingService
{
    return App::make(RecordingService::class);
}

function recycleBin(): RecycleBinService
{
    return App::make(RecycleBinService::class);
}

function linkService(): RecordingLinkService
{
    return App::make(RecordingLinkService::class);
}

function purgeService(): RecordingPurgeService
{
    return App::make(RecordingPurgeService::class);
}

function createUser(string $name = 'Aino'): User
{
    return User::query()
        ->create([
            'name' => $name,
        ]);
}

function unusedKey(): int|string
{
    return TestKeys::$areUlids ? Str::padLeft('999999', 26, '0') : 999999;
}

function skipWhenMadeFromIntegerKeys(string $identifier, string $other = ''): void
{
    if (TestKeys::$areUlids && ($identifier === SqidIdentifier::class || $other === 'sqid')) {
        test()->markTestSkipped('Sqids are made from integer keys.');
    }
}

function signIn(?User $user = null): User
{
    $user ??= createUser();

    test()->actingAs($user);

    recordingService()->recordAs($user);

    return $user;
}

function recordNote(string $name = 'Plan', ?Recording $parent = null): Recording
{
    return recordingService()->record(new Note([
        'name' => $name,
    ]), $parent);
}

function recordTag(string $name): Recording
{
    return recordingService()->record(new Tag([
        'name' => $name,
    ]));
}

function archivedNote(string $name = 'Plan', ?Recording $parent = null): Recording
{
    $recording = recordNote($name, $parent);

    recordingService()->archive($recording);

    return freshRecording($recording);
}

function archiveOrDiscard(Recording $recording, RecordingStatus $status): void
{
    recordingService()->archive($recording);

    if ($status === RecordingStatus::Discarded) {
        recordingService()->discard($recording);
    }
}

function purge(Recording $recording): void
{
    purgeService()->purge(freshRecording($recording));
}

function recordingExists(Recording $recording): bool
{
    return Recordings::recordings()
        ->withInactive()
        ->whereKey($recording->getKey())
        ->exists();
}

function freshRecording(Recording $recording): Recording
{
    return Recordings::recordings()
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

function signOut(): void
{
    Auth::logout();

    // The creator recordAs() set for the rest of the test.
    Context::forget('recording.creator_id');
}

/**
 * @param  list<int|string>  $identifiers
 * @return Collection<int, Recording>
 */
function allowedInRecycleBin(User $user, array $identifiers, string $ability): Collection
{
    return recycleBin()
        ->archivedRootsVisibleTo($user)
        ->whereIdentifierIn($identifiers)
        ->get()
        ->filter(fn (Recording $recording): bool => Gate::forUser($user)->allows($ability, $recording));
}

/**
 * @return list<int|string>
 */
function keysInRecycleBinFor(User $user): array
{
    return recycleBin()
        ->archivedRootsVisibleTo($user)
        ->pluck('recordings.id')
        ->all();
}

function registerNotesInRecycleBin(?User $restorer = null): RecycleBinService
{
    if ($restorer !== null) {
        NotePolicy::$restorerKeys = [$restorer->getKey()];
    }

    recycleBin()->register(Note::class, 'Note');

    return recycleBin();
}

function defineNoteTagsLink(): void
{
    linkService()->define('note.tags', new RecordingLink(
        from: Note::class,
        to: Tag::class,
        table: 'note_tag',
        fromColumn: 'note_id',
        toColumn: 'tag_id',
        where: ['role' => 'label'],
    ));
}

function workIn(Team $team): void
{
    CurrentTeam::$teamKey = $team->getKey();
}

/**
 * @return array{Team, Team}
 */
function createTeamsAndWorkInTheFirst(): array
{
    $first = Team::query()
        ->create([
            'name' => 'Helsinki',
        ]);

    $second = Team::query()
        ->create([
            'name' => 'Tallinn',
        ]);

    workIn($first);

    return [$first, $second];
}
