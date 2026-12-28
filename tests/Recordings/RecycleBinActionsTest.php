<?php

declare(strict_types=1);

use Haztakki\Recordings\Contracts\DecidesRecycleBinRetention;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Events\RecordingsPurging;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\RecycleBin\ConfiguredRetention;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\OwnArchivedItems;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->user = signIn();

    registerNotesInRecycleBin($this->user);
});

it('skips restoring items the visibility contract hides', function (): void {
    Config::set('haztakki-recordings.recycle_bin.visibility', OwnArchivedItems::class);

    $mine = archivedNote('Mine');

    $theirs = recordingService()->recordAs(createUser('Ville'), fn (): Recording => archivedNote('Theirs'));

    expect(recycleBin()->restore(allowedInRecycleBin($this->user, [$mine->identifier(), $theirs->identifier()], 'restore')))->toBe(1)
        ->and(statusOf($mine))->toBe(RecordingStatus::Active)
        ->and(statusOf($theirs))->toBe(RecordingStatus::Archived);
});

it('records the reason for deleting forever', function (): void {
    $archived = archivedNote();

    recycleBin()->deleteForever(allowedInRecycleBin($this->user, [$archived->identifier()], 'forceDelete'), 'Duplicate');

    expect(latestHistoryEntryOf($archived)->payload['reason'] ?? null)->toBe('Duplicate');
});

it('skips deleting forever when the content policy says no', function (): void {
    NotePolicy::$restorerKeys = [];

    $archived = archivedNote();

    expect(recycleBin()->deleteForever(allowedInRecycleBin($this->user, [$archived->identifier()], 'forceDelete')))->toBe(0)
        ->and(statusOf($archived))->toBe(RecordingStatus::Archived);
});

it('removes only items past the retention period with the purge command', function (?int $configured, int $days): void {
    Date::setTestNow('2026-12-01 09:00:00');

    $old = archivedNote('Old');
    $recent = archivedNote('Recent');

    $discardedBeforeRetention = Date::now()
        ->subDays($days)
        ->subMinute();

    Date::setTestNow($discardedBeforeRetention);

    recordingService()->discard($old);

    Date::setTestNow('2026-12-01 08:00:00');

    recordingService()->discard($recent);

    Date::setTestNow('2026-12-01 09:00:00');

    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', $configured);

    signOut();

    $this->artisan('recordings:purge')
        ->expectsOutput('Purged 1 item.')
        ->assertSuccessful();

    $remainingKeys = Recordings::recordings()
        ->withInactive()
        ->pluck('id')
        ->all();

    expect($remainingKeys)->toBe([$recent->getKey()]);
})
    ->with([
        'configured' => [14, 14],
        'unset' => [null, 90],
    ]);

it('denies when a content policy answers with a denied response', function (): void {
    $recording = archivedNote();

    expect(Gate::forUser($this->user)->allows('view', $recording))->toBeFalse();
});

it("applies the content policy's before check to recordings", function (): void {
    NotePolicy::$restorerKeys = [];
    NotePolicy::$adminKeys = [$this->user->getKey()];

    $recording = archivedNote();

    expect(recycleBin()->restore(allowedInRecycleBin($this->user, [$recording->identifier()], 'restore')))->toBe(1)
        ->and(statusOf($recording))->toBe(RecordingStatus::Active);
});

it('skips an item whose purge fails while deleting forever, and carries on', function (): void {
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', 0);

    Exceptions::fake();

    $blocked = archivedNote('Blocked');
    $purged = archivedNote('Purged');

    Event::listen(RecordingsPurging::class, function (RecordingsPurging $event) use ($blocked): void {
        if (in_array($blocked->getKey(), $event->recordingIds, true)) {
            throw new RuntimeException('Blocked by a foreign key.');
        }
    });

    expect(recycleBin()->deleteForever(allowedInRecycleBin($this->user, [$blocked->identifier(), $purged->identifier()], 'forceDelete')))->toBe(1)
        ->and(statusOf($blocked))->toBe(RecordingStatus::Archived)
        ->and(recordingExists($purged))->toBeFalse();

    Exceptions::assertReported(RuntimeException::class);
});

it('reads retention once for the whole batch when deleting forever', function (): void {
    $retention = new class extends ConfiguredRetention
    {
        public int $reads = 0;

        public function discardedRetentionInDays(?Model $tenant): int
        {
            $this->reads++;

            return parent::discardedRetentionInDays($tenant);
        }
    };

    App::instance(DecidesRecycleBinRetention::class, $retention);

    $identifiers = array_map(fn (string $name): int|string => archivedNote($name)->identifier(), ['First', 'Second', 'Third']);

    expect(recycleBin()->deleteForever(allowedInRecycleBin($this->user, $identifiers, 'forceDelete')))->toBe(3)
        ->and($retention->reads)->toBe(1);
});

it('leaves deciding who may restore from the Recycle Bin to the caller', function (): void {
    NotePolicy::$restorerKeys = [];

    $recording = archivedNote();

    expect(recycleBin()->restore([$recording]))->toBe(1)
        ->and(statusOf($recording))->toBe(RecordingStatus::Active);
});

it('skips items that are no longer in the Recycle Bin', function (): void {
    $restored = archivedNote('Restored');
    $active = recordNote('Active');

    recycleBin()->restore([$restored]);

    expect(recycleBin()->restore([$restored, $active]))->toBe(0)
        ->and(recycleBin()->deleteForever([$restored, $active]))->toBe(0)
        ->and(statusOf($active))->toBe(RecordingStatus::Active);
});
