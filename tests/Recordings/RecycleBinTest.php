<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Events\RecycleBinChanged;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\RecycleBin\ConfiguredRetention;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\OwnArchivedItems;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Haztakki\Recordings\Tests\Fixtures\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->user = signIn();

    NotePolicy::$restorerKeys = [$this->user->getKey()];

    recycleBin()->register(Note::class, 'Note');
});

function recycleBin(): RecycleBinService
{
    return App::make(RecycleBinService::class);
}

function archivedNote(string $name = 'Plan', ?Recording $parent = null): Recording
{
    $recording = recordNote($name, $parent);

    recordingService()->archive($recording);

    return freshRecording($recording);
}

/**
 * @return list<int>
 */
function keysInRecycleBinFor(User $user): array
{
    return recycleBin()->archivedRootsVisibleTo($user)
        ->pluck('recordings.id')
        ->all();
}

test('the Recycle Bin lists archived roots of registered types', function (): void {
    $archived = archivedNote();
    recordNote('Still active');
    $tag = recordingService()->record(new Tag(['name' => 'Unregistered']));
    recordingService()->archive($tag);

    expect(keysInRecycleBinFor($this->user))->toBe([$archived->getKey()]);
});

test('items archived along with their parent only show the parent', function (): void {
    $parent = recordNote('Parent');
    recordNote('Child', $parent);

    recordingService()->archive($parent);

    expect(keysInRecycleBinFor($this->user))->toBe([$parent->getKey()]);
});

test('the Recycle Bin knows who archived each item', function (): void {
    archivedNote();

    expect(recycleBin()->archivedRootsVisibleTo($this->user)->sole()->archiverKey())->toBe($this->user->getKey());
});

test('the visibility contract narrows what each person sees', function (): void {
    Config::set('haztakki-recordings.recycle_bin.visibility', OwnArchivedItems::class);

    $mine = archivedNote('Mine');
    $someoneElse = createUser('Ville');

    recordingService()->recordAs($someoneElse, fn (): Recording => archivedNote('Theirs'));

    expect(keysInRecycleBinFor($this->user))->toBe([$mine->getKey()]);
});

test('restoring goes through the content policy', function (): void {
    $archived = archivedNote();

    expect(recycleBin()->restore($this->user, [$archived->identifier()]))->toBe(1)
        ->and(statusOf($archived))->toBe(RecordingStatus::Active);
});

test('restoring is skipped when the content policy says no', function (): void {
    NotePolicy::$restorerKeys = [];

    $archived = archivedNote();

    expect(recycleBin()->restore($this->user, [$archived->identifier()]))->toBe(0)
        ->and(statusOf($archived))->toBe(RecordingStatus::Archived);
});

test('changes in the Recycle Bin are announced', function (): void {
    Event::fake([RecycleBinChanged::class]);

    $archived = archivedNote();

    recycleBin()->restore($this->user, [$archived->identifier()]);

    Event::assertDispatched(RecycleBinChanged::class, fn (RecycleBinChanged $event): bool => $event->recording->is($archived));
});

test('deleting forever discards the item and keeps its rows during retention', function (): void {
    $archived = archivedNote();

    expect(recycleBin()->deleteForever($this->user, [$archived->identifier()], 'Duplicate'))->toBe(1)
        ->and(statusOf($archived))->toBe(RecordingStatus::Discarded);
});

test('deleting forever with no retention purges at once', function (): void {
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', 0);

    $archived = archivedNote();

    recycleBin()->deleteForever($this->user, [$archived->identifier()]);

    expect(Recording::query()->withInactive()->whereKey($archived->getKey())->exists())->toBeFalse();
});

test('the purge command removes items once their retention has passed', function (): void {
    $archived = archivedNote();

    recycleBin()->deleteForever($this->user, [$archived->identifier()]);

    $this->artisan('recordings:purge')
        ->expectsOutput('Purged 0 items.');

    Date::setTestNow(Date::now()->addDays(91));

    $this->artisan('recordings:purge --dry-run')
        ->expectsOutput('1 item would be purged.');

    expect(Recording::query()->withInactive()->whereKey($archived->getKey())->exists())->toBeTrue();

    $this->artisan('recordings:purge')
        ->expectsOutput('Purged 1 item.');

    expect(Recording::query()->withInactive()->whereKey($archived->getKey())->exists())->toBeFalse();
});

test('archived items are deleted forever by the app once their retention has passed', function (): void {
    Config::set('haztakki-recordings.recycle_bin.archived_retention_in_days', 30);

    $archived = archivedNote();

    Date::setTestNow(Date::now()->addDays(31));

    $this->artisan('recordings:purge')
        ->expectsOutput('Deleted 1 expired item forever.');

    expect(statusOf($archived))->toBe(RecordingStatus::Discarded)
        ->and(latestHistoryEntryOf($archived)->creator_id)->toBeNull();
});

test('the purge command warns when archived items wait but no types are registered', function (): void {
    archivedNote();

    App::forgetInstance(RecycleBinService::class);

    $this->artisan('recordings:purge')
        ->expectsOutputToContain('No Recycle Bin types are registered');
});

test('the purge command gives no warning once types are registered', function (): void {
    archivedNote();

    $this->artisan('recordings:purge')
        ->doesntExpectOutputToContain('No Recycle Bin types are registered');
});

test('archived items stay until someone acts when archived retention is unset', function (): void {
    $archived = archivedNote();

    Date::setTestNow(Date::now()->addYears(5));

    $this->artisan('recordings:purge')
        ->expectsOutput('Deleted 0 expired items forever.');

    expect(statusOf($archived))->toBe(RecordingStatus::Archived);
});

test('invalid retention falls back to safe defaults', function (mixed $configured, ?int $archived, int $discarded): void {
    Config::set('haztakki-recordings.recycle_bin.archived_retention_in_days', $configured);
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', $configured);

    $retention = new ConfiguredRetention;

    expect($retention->archivedRetentionInDays(null))->toBe($archived)
        ->and($retention->discardedRetentionInDays(null))->toBe($discarded);
})
    ->with([
        'unset' => [null, null, 90],
        'not a number' => ['soon', null, 90],
        'negative' => [-5, null, 90],
        'zero' => [0, null, 0],
        'a number' => [14, 14, 14],
    ]);
