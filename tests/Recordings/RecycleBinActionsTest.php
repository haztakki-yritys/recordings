<?php

declare(strict_types=1);

use Haztakki\Recordings\Contracts\DecidesRecycleBinRetention;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Events\RecordingsPurging;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\RecycleBin\ConfiguredRetention;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\OwnArchivedItems;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->user = signIn();

    NotePolicy::$restorerKeys = [$this->user->getKey()];

    binService()->register(Note::class, 'Note');
});

function binService(): RecycleBinService
{
    return App::make(RecycleBinService::class);
}

function archivedNoteInBin(string $name = 'Plan'): Recording
{
    $recording = recordNote($name);

    recordingService()->archive($recording);

    return freshRecording($recording);
}

test('restoring skips items the visibility contract hides', function (): void {
    Config::set('haztakki-recordings.recycle_bin.visibility', OwnArchivedItems::class);

    $mine = archivedNoteInBin('Mine');

    $theirs = recordingService()->recordAs(createUser('Ville'), fn (): Recording => archivedNoteInBin('Theirs'));

    expect(binService()->restore($this->user, [$mine->identifier(), $theirs->identifier()]))->toBe(1)
        ->and(statusOf($mine))->toBe(RecordingStatus::Active)
        ->and(statusOf($theirs))->toBe(RecordingStatus::Archived);
});

test('deleting forever records the reason', function (): void {
    $archived = archivedNoteInBin();

    binService()->deleteForever($this->user, [$archived->identifier()], 'Duplicate');

    expect(latestHistoryEntryOf($archived)->payload['reason'] ?? null)->toBe('Duplicate');
});

test('deleting forever is skipped when the content policy says no', function (): void {
    NotePolicy::$restorerKeys = [];

    $archived = archivedNoteInBin();

    expect(binService()->deleteForever($this->user, [$archived->identifier()]))->toBe(0)
        ->and(statusOf($archived))->toBe(RecordingStatus::Archived);
});

test('the purge command only removes items past the retention period', function (?int $configured, int $days): void {
    Date::setTestNow('2026-12-01 09:00:00');

    $old = archivedNoteInBin('Old');
    $recent = archivedNoteInBin('Recent');

    Date::setTestNow(Date::now()->subDays($days)->subMinute());

    recordingService()->discard($old);

    Date::setTestNow('2026-12-01 08:00:00');

    recordingService()->discard($recent);

    Date::setTestNow('2026-12-01 09:00:00');

    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', $configured);

    Auth::logout();

    $this->artisan('recordings:purge')
        ->expectsOutput('Purged 1 item.')
        ->assertSuccessful();

    $remainingKeys = Recording::query()
        ->withInactive()
        ->pluck('id')
        ->all();

    expect($remainingKeys)->toBe([$recent->getKey()]);
})
    ->with([
        'configured' => [14, 14],
        'unset' => [null, 90],
    ]);

test('a content policy that answers with a denied response denies', function (): void {
    $recording = archivedNoteInBin();

    expect(Gate::forUser($this->user)->allows('view', $recording))->toBeFalse();
});

test("the content policy's before check applies to recordings", function (): void {
    NotePolicy::$restorerKeys = [];
    NotePolicy::$adminKeys = [$this->user->getKey()];

    $recording = archivedNoteInBin();

    expect(binService()->restore($this->user, [$recording->identifier()]))->toBe(1)
        ->and(statusOf($recording))->toBe(RecordingStatus::Active);
});

test('a purge that fails while deleting forever skips that item and carries on', function (): void {
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', 0);
    Exceptions::fake();

    $blocked = archivedNoteInBin('Blocked');
    $purged = archivedNoteInBin('Purged');

    Event::listen(RecordingsPurging::class, function (RecordingsPurging $event) use ($blocked): void {
        if (in_array($blocked->getKey(), $event->recordingIds, true)) {
            throw new RuntimeException('Blocked by a foreign key.');
        }
    });

    expect(binService()->deleteForever($this->user, [$blocked->identifier(), $purged->identifier()]))->toBe(1)
        ->and(statusOf($blocked))->toBe(RecordingStatus::Archived)
        ->and(Recording::query()->withInactive()->whereKey($purged->getKey())->exists())->toBeFalse();

    Exceptions::assertReported(RuntimeException::class);
});

test('deleting forever reads retention once for the whole batch', function (): void {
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

    $identifiers = array_map(fn (string $name): int|string => archivedNoteInBin($name)->identifier(), ['First', 'Second', 'Third']);

    expect(binService()->deleteForever($this->user, $identifiers))->toBe(3)
        ->and($retention->reads)->toBe(1);
});
