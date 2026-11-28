<?php

declare(strict_types=1);

use Haztakki\Recordings\Links\RecordingLink;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Rules\RecordingRules;
use Haztakki\Recordings\Services\RecordingLinkService;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tests\Fixtures\CurrentTeam;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\RetentionByTeam;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Haztakki\Recordings\Tests\Fixtures\Team;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Validator;

beforeEach(function (): void {
    $this->user = signIn();

    $this->firstTeam = Team::query()
        ->create([
            'name' => 'Helsinki',
        ]);

    $this->secondTeam = Team::query()
        ->create([
            'name' => 'Tallinn',
        ]);

    workIn($this->firstTeam);
});

function workIn(Team $team): void
{
    CurrentTeam::$teamKey = $team->getKey();
}

function recordInTeam(Team $team, string $name = 'Plan', ?Recording $parent = null): Recording
{
    workIn($team);

    return recordNote($name, $parent);
}

test('recordings and their history belong to the current tenant', function (): void {
    $recording = recordNote();

    expect($recording->tenantKey())->toBe($this->firstTeam->getKey())
        ->and($recording->tenant()->sole()->is($this->firstTeam))->toBeTrue()
        ->and(latestHistoryEntryOf($recording)->tenantKey())->toBe($this->firstTeam->getKey());
});

test('recording without a current tenant is refused', function (): void {
    CurrentTeam::$teamKey = null;

    recordNote();
})
    ->throws(LogicException::class, 'No current tenant is set');

test('queries only see the current tenant unless asked otherwise', function (): void {
    $first = recordInTeam($this->firstTeam);
    $second = recordInTeam($this->secondTeam);

    workIn($this->firstTeam);

    expect(Recording::query()->pluck('id')->all())->toBe([$first->getKey()])
        ->and(RecordingEvent::query()->pluck('recording_id')->all())->toBe([$first->getKey()])
        ->and(Recording::query()->withoutTenant()->count())->toBe(2)
        ->and(Recording::query()->whereTenant($this->secondTeam)->pluck('id')->all())->toBe([$second->getKey()]);
});

test('a recording cannot be created under a parent in another tenant', function (): void {
    $parent = recordInTeam($this->firstTeam);

    recordInTeam($this->secondTeam, 'Child', $parent);
})
    ->throws(LogicException::class, 'same tenant');

test('a recording cannot move under a parent in another tenant', function (): void {
    $parent = recordInTeam($this->firstTeam);
    $other = recordInTeam($this->secondTeam);

    recordingService()->move($other, $parent);
})
    ->throws(LogicException::class, 'same tenant');

test('a recording from another tenant than the current one cannot change', function (Closure $change): void {
    $recording = recordInTeam($this->secondTeam);
    $parent = recordInTeam($this->secondTeam, 'Parent');

    recordingService()->archive($archived = recordInTeam($this->secondTeam, 'Archived'));

    workIn($this->firstTeam);

    $change($recording, $parent, freshRecording($archived));
})
    ->with([
        'revise' => [fn (Recording $recording) => recordingService()->revise($recording, ['name' => 'Changed'])],
        'move' => [fn (Recording $recording, Recording $parent) => recordingService()->move($recording, $parent)],
        'place' => [fn (Recording $recording) => recordingService()->place([$recording], 0)],
        'archive' => [fn (Recording $recording) => recordingService()->archive($recording)],
        'restore' => [fn (Recording $recording, Recording $parent, Recording $archived) => recordingService()->restore($archived)],
        'discard' => [fn (Recording $recording, Recording $parent, Recording $archived) => recordingService()->discard($archived)],
    ])
    ->throws(LogicException::class, 'belongs to another tenant than the current one');

test('with no current tenant a change may reach any tenant', function (): void {
    $recording = recordInTeam($this->secondTeam);

    CurrentTeam::$teamKey = null;

    recordingService()->archive($recording);

    expect(freshRecording($recording)->isArchived())->toBeTrue();
});

test('links never reach into another tenant', function (): void {
    App::make(RecordingLinkService::class)->define('note.tags', new RecordingLink(
        from: Note::class,
        to: Tag::class,
        table: 'note_tag',
        fromColumn: 'note_id',
        toColumn: 'tag_id',
    ));

    workIn($this->secondTeam);

    $tag = recordingService()->record(new Tag([
        'name' => 'Elsewhere',
    ]));

    $note = recordInTeam($this->firstTeam);

    App::make(RecordingLinkService::class)->sync('note.tags', $note, [$tag->getKey()]);
})
    ->throws(LogicException::class, 'same tenant');

test('the exists rule only accepts recordings in the current tenant', function (): void {
    $mine = recordInTeam($this->firstTeam);
    $theirs = recordInTeam($this->secondTeam);

    workIn($this->firstTeam);

    $passes = fn (Recording $recording): bool => Validator::make(
        ['note' => $recording->getKey()],
        ['note' => [RecordingRules::exists(Note::class)]],
    )->passes();

    expect($passes($mine))->toBeTrue()
        ->and($passes($theirs))->toBeFalse();
});

test('the Recycle Bin only lists the current tenant', function (): void {
    $recycleBin = App::make(RecycleBinService::class);
    $recycleBin->register(Note::class, 'Note');

    $mine = recordInTeam($this->firstTeam);
    recordingService()->archive($mine);

    $theirs = recordInTeam($this->secondTeam);
    recordingService()->archive($theirs);

    workIn($this->firstTeam);

    expect($recycleBin->archivedRootsVisibleTo($this->user)->pluck('recordings.id')->all())->toBe([$mine->getKey()]);
});

test('the purge reads retention for each tenant', function (): void {
    Config::set('haztakki-recordings.recycle_bin.retention', RetentionByTeam::class);

    RetentionByTeam::$discardedDaysByTeam = [
        $this->firstTeam->getKey() => 7,
    ];

    NotePolicy::$restorerKeys = [$this->user->getKey()];

    $recycleBin = App::make(RecycleBinService::class);
    $recycleBin->register(Note::class, 'Note');

    $short = recordInTeam($this->firstTeam);
    recordingService()->archive($short);
    $recycleBin->deleteForever($this->user, [freshRecording($short)->identifier()]);

    $long = recordInTeam($this->secondTeam);
    recordingService()->archive($long);
    $recycleBin->deleteForever($this->user, [freshRecording($long)->identifier()]);

    Date::setTestNow(Date::now()->addDays(8));

    $this->artisan('recordings:purge')
        ->expectsOutput('Purged 1 item.');

    expect(Recording::query()->withoutTenant()->withInactive()->pluck('id')->all())->toBe([$long->getKey()]);
});

test('the purge command works with no current tenant, as it does from the scheduler', function (): void {
    Config::set('haztakki-recordings.recycle_bin.archived_retention_in_days', 30);
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', 0);

    App::make(RecycleBinService::class)->register(Note::class, 'Note');

    $first = recordInTeam($this->firstTeam);
    recordingService()->archive($first);

    $second = recordInTeam($this->secondTeam);
    recordingService()->archive($second);

    CurrentTeam::$teamKey = null;

    Date::setTestNow(Date::now()->addDays(31));

    $this->artisan('recordings:purge')
        ->expectsOutput('Deleted 2 expired items forever.');

    expect(Recording::query()->withoutTenant()->withInactive()->count())->toBe(0);
});

test('top-level siblings are numbered within their own tenant', function (): void {
    $first = recordInTeam($this->firstTeam, 'First');
    $theirs = recordInTeam($this->secondTeam, 'Theirs');
    $second = recordInTeam($this->firstTeam, 'Second');

    recordingService()->place([$second], 0);

    expect($theirs->position)->toBe(0)
        ->and(freshRecording($theirs)->position)->toBe(0)
        ->and(freshRecording($second)->position)->toBe(0)
        ->and(freshRecording($first)->position)->toBe(1);
});

test("recordings from another tenant cannot be placed alongside the current one's", function (): void {
    $mine = recordInTeam($this->firstTeam, 'Mine');
    $theirs = recordInTeam($this->secondTeam, 'Theirs');
    recordInTeam($this->secondTeam, 'Also theirs');

    workIn($this->firstTeam);

    expect(fn () => recordingService()->place([$mine, $theirs], 1))
        ->toThrow(LogicException::class, 'belongs to another tenant')
        ->and(freshRecording($theirs)->position)->toBe(0);
});

test("an item in another tenant's Recycle Bin is never visible", function (): void {
    $recycleBin = App::make(RecycleBinService::class);
    $recycleBin->register(Note::class, 'Note');

    $theirs = recordInTeam($this->secondTeam);
    recordingService()->archive($theirs);

    workIn($this->firstTeam);

    expect($recycleBin->isVisibleTo($this->user, freshRecording($theirs)))->toBeFalse();
});

test('touching never reaches a recording in another tenant', function (): void {
    Date::setTestNow('2026-11-20 09:00:00');

    $theirs = recordInTeam($this->secondTeam);

    Date::setTestNow('2026-11-20 10:00:00');

    workIn($this->firstTeam);

    recordingService()->touch($theirs->getKey(), Note::class);

    expect(freshRecording($theirs)->updated_at?->toDateTimeString())->toBe('2026-11-20 09:00:00');
});
