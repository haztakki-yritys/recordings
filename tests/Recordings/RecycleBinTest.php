<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Events\RecycleBinChanged;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\RecycleBin\ConfiguredRetention;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\OwnArchivedItems;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->user = signIn();

    registerNotesInRecycleBin($this->user);
});

it('lists archived roots of registered types in the Recycle Bin', function (): void {
    $archived = archivedNote();

    recordNote('Still active');

    $tag = recordTag('Unregistered');

    recordingService()->archive($tag);

    expect(keysInRecycleBinFor($this->user))->toBe([$archived->getKey()]);
});

it('shows only the parent of items archived along with it', function (): void {
    $parent = recordNote('Parent');

    recordNote('Child', $parent);

    recordingService()->archive($parent);

    expect(keysInRecycleBinFor($this->user))->toBe([$parent->getKey()]);
});

it('knows who archived each item in the Recycle Bin', function (): void {
    archivedNote();

    $archiverKey = recycleBin()
        ->archivedRootsVisibleTo($this->user)
        ->sole()
        ->archiverKey();

    expect($archiverKey)->toBe($this->user->getKey());
});

it('narrows what each person sees through the visibility contract', function (): void {
    Config::set('haztakki-recordings.recycle_bin.visibility', OwnArchivedItems::class);

    $mine = archivedNote('Mine');
    $someoneElse = createUser('Ville');

    recordingService()->recordAs($someoneElse, fn (): Recording => archivedNote('Theirs'));

    expect(keysInRecycleBinFor($this->user))->toBe([$mine->getKey()]);
});

it('restores an item through the content policy', function (): void {
    $archived = archivedNote();

    expect(recycleBin()->restore(allowedInRecycleBin($this->user, [$archived->identifier()], 'restore')))->toBe(1)
        ->and(statusOf($archived))->toBe(RecordingStatus::Active);
});

it('skips restoring an item when the content policy says no', function (): void {
    NotePolicy::$restorerKeys = [];

    $archived = archivedNote();

    expect(recycleBin()->restore(allowedInRecycleBin($this->user, [$archived->identifier()], 'restore')))->toBe(0)
        ->and(statusOf($archived))->toBe(RecordingStatus::Archived);
});

it('announces changes in the Recycle Bin', function (): void {
    Event::fake([RecycleBinChanged::class]);

    $archived = archivedNote();

    recycleBin()->restore(allowedInRecycleBin($this->user, [$archived->identifier()], 'restore'));

    Event::assertDispatched(RecycleBinChanged::class, fn (RecycleBinChanged $event): bool => $event->recording->is($archived));
});

it('discards an item deleted forever and keeps its rows during retention', function (): void {
    $archived = archivedNote();

    expect(recycleBin()->deleteForever(allowedInRecycleBin($this->user, [$archived->identifier()], 'forceDelete'), 'Duplicate'))->toBe(1)
        ->and(statusOf($archived))->toBe(RecordingStatus::Discarded);
});

it('purges an item deleted forever at once when there is no retention', function (): void {
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', 0);

    $archived = archivedNote();

    recycleBin()->deleteForever(allowedInRecycleBin($this->user, [$archived->identifier()], 'forceDelete'));

    expect(recordingExists($archived))->toBeFalse();
});

it('removes items with the purge command once their retention has passed', function (): void {
    $archived = archivedNote();

    recycleBin()->deleteForever(allowedInRecycleBin($this->user, [$archived->identifier()], 'forceDelete'));

    $this->artisan('recordings:purge')
        ->expectsOutput('Purged 0 items.');

    Date::setTestNow(Date::now()->addDays(91));

    $this->artisan('recordings:purge --dry-run')
        ->expectsOutput('1 item would be purged.');

    expect(recordingExists($archived))->toBeTrue();

    $this->artisan('recordings:purge')
        ->expectsOutput('Purged 1 item.');

    expect(recordingExists($archived))->toBeFalse();
});

it('deletes archived items forever as the application once their retention has passed', function (): void {
    Config::set('haztakki-recordings.recycle_bin.archived_retention_in_days', 30);

    $archived = archivedNote();

    Date::setTestNow(Date::now()->addDays(31));

    $this->artisan('recordings:purge')
        ->expectsOutput('Deleted 1 expired item forever.');

    expect(statusOf($archived))->toBe(RecordingStatus::Discarded)
        ->and(latestHistoryEntryOf($archived)->creator_id)->toBeNull();
});

it('warns from the purge command when archived items wait but no types are registered', function (): void {
    archivedNote();

    App::forgetInstance(RecycleBinService::class);

    $this->artisan('recordings:purge')
        ->expectsOutputToContain('No Recycle Bin types are registered');
});

it('gives no warning from the purge command once types are registered', function (): void {
    archivedNote();

    $this->artisan('recordings:purge')
        ->doesntExpectOutputToContain('No Recycle Bin types are registered');
});

it('keeps archived items until someone acts when archived retention is unset', function (): void {
    $archived = archivedNote();

    Date::setTestNow(Date::now()->addYears(5));

    $this->artisan('recordings:purge')
        ->expectsOutput('Deleted 0 expired items forever.');

    expect(statusOf($archived))->toBe(RecordingStatus::Archived);
});

it('falls back to safe defaults for invalid retention', function (mixed $configured, ?int $archived, int $discarded): void {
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
