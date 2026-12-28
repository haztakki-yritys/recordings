<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Rules\RecordingRules;
use Haztakki\Recordings\Tenancy\Tenancy;
use Haztakki\Recordings\Tests\Fixtures\CurrentTeam;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\RetentionByTeam;
use Haztakki\Recordings\Tests\Fixtures\Team;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Validator;

beforeEach(function (): void {
    $this->user = signIn();

    [$this->firstTeam, $this->secondTeam] = createTeamsAndWorkInTheFirst();
});

function recordInTeam(Team $team, string $name = 'Plan', ?Recording $parent = null): Recording
{
    workIn($team);

    return recordNote($name, $parent);
}

it('puts recordings and their history in the current tenant', function (): void {
    $recording = recordNote();

    $tenant = $recording->tenant()->sole();

    expect($recording->tenantKey())->toBe($this->firstTeam->getKey())
        ->and($tenant->is($this->firstTeam))->toBeTrue()
        ->and(latestHistoryEntryOf($recording)->tenantKey())->toBe($this->firstTeam->getKey());
});

it('refuses to record without a current tenant', function (): void {
    CurrentTeam::$teamKey = null;

    recordNote();
})
    ->throws(LogicException::class, 'No current tenant is set');

it('limits queries to the current tenant unless asked otherwise', function (): void {
    $first = recordInTeam($this->firstTeam);
    $second = recordInTeam($this->secondTeam);

    workIn($this->firstTeam);

    $visibleKeys = Recordings::recordings()
        ->pluck('id')
        ->all();

    $visibleHistoryKeys = Recordings::recordingEvents()
        ->pluck('recording_id')
        ->all();

    $countInEveryTenant = Recordings::recordings()
        ->withoutTenant()
        ->count();

    $secondTeamKeys = Recordings::recordings()
        ->whereTenant($this->secondTeam)
        ->pluck('id')
        ->all();

    expect($visibleKeys)->toBe([$first->getKey()])
        ->and($visibleHistoryKeys)->toBe([$first->getKey()])
        ->and($countInEveryTenant)->toBe(2)
        ->and($secondTeamKeys)->toBe([$second->getKey()]);
});

it('refuses to create a recording under a parent in another tenant', function (): void {
    $parent = recordInTeam($this->firstTeam);

    recordInTeam($this->secondTeam, 'Child', $parent);
})
    ->throws(LogicException::class, 'same tenant');

it('refuses to move a recording under a parent in another tenant', function (): void {
    $parent = recordInTeam($this->firstTeam);
    $other = recordInTeam($this->secondTeam);

    recordingService()->move($other, $parent);
})
    ->throws(LogicException::class, 'same tenant');

it('refuses to change a recording from another tenant than the current one', function (Closure $change): void {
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

it('lets a change reach any tenant when there is no current tenant', function (): void {
    $recording = recordInTeam($this->secondTeam);

    CurrentTeam::$teamKey = null;

    recordingService()->archive($recording);

    expect(freshRecording($recording)->isArchived())->toBeTrue();
});

it('never reaches into another tenant with links', function (): void {
    defineNoteTagsLink();

    workIn($this->secondTeam);

    $tag = recordTag('Elsewhere');

    $note = recordInTeam($this->firstTeam);

    linkService()->sync('note.tags', $note, [$tag->getKey()]);
})
    ->throws(LogicException::class, 'same tenant');

it('accepts only recordings in the current tenant with the exists rule', function (): void {
    $mine = recordInTeam($this->firstTeam);
    $theirs = recordInTeam($this->secondTeam);

    workIn($this->firstTeam);

    $passes = fn (Recording $recording): bool => Validator::make(
        ['note' => $recording->identifier()],
        ['note' => [RecordingRules::exists(Note::class)]],
    )->passes();

    expect($passes($mine))->toBeTrue()
        ->and($passes($theirs))->toBeFalse();
});

it('lists only the current tenant in the Recycle Bin', function (): void {
    registerNotesInRecycleBin();

    $mine = recordInTeam($this->firstTeam);

    recordingService()->archive($mine);

    $theirs = recordInTeam($this->secondTeam);

    recordingService()->archive($theirs);

    workIn($this->firstTeam);

    expect(keysInRecycleBinFor($this->user))->toBe([$mine->getKey()]);
});

it('reads retention for each tenant when purging', function (): void {
    Config::set('haztakki-recordings.recycle_bin.retention', RetentionByTeam::class);

    RetentionByTeam::$discardedDaysByTeam = [
        $this->firstTeam->getKey() => 7,
    ];

    $recycleBin = registerNotesInRecycleBin($this->user);

    $short = recordInTeam($this->firstTeam);

    recordingService()->archive($short);

    $recycleBin->deleteForever(allowedInRecycleBin($this->user, [freshRecording($short)->identifier()], 'forceDelete'));

    $long = recordInTeam($this->secondTeam);

    recordingService()->archive($long);

    $recycleBin->deleteForever(allowedInRecycleBin($this->user, [freshRecording($long)->identifier()], 'forceDelete'));

    Date::setTestNow(Date::now()->addDays(8));

    $this->artisan('recordings:purge')
        ->expectsOutput('Purged 1 item.');

    $remainingKeys = Recordings::recordings()
        ->withoutTenant()
        ->withInactive()
        ->pluck('id')
        ->all();

    expect($remainingKeys)->toBe([$long->getKey()]);
});

it('runs the purge command with no current tenant, as the scheduler does', function (): void {
    Config::set('haztakki-recordings.recycle_bin.archived_retention_in_days', 30);
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', 0);

    registerNotesInRecycleBin();

    $first = recordInTeam($this->firstTeam);

    recordingService()->archive($first);

    $second = recordInTeam($this->secondTeam);

    recordingService()->archive($second);

    CurrentTeam::$teamKey = null;

    Date::setTestNow(Date::now()->addDays(31));

    $this->artisan('recordings:purge')
        ->expectsOutput('Deleted 2 expired items forever.');

    $remainingRecordings = Recordings::recordings()
        ->withoutTenant()
        ->withInactive()
        ->count();

    expect($remainingRecordings)->toBe(0);
});

it('numbers top-level siblings within their own tenant', function (): void {
    $first = recordInTeam($this->firstTeam, 'First');
    $theirs = recordInTeam($this->secondTeam, 'Theirs');
    $second = recordInTeam($this->firstTeam, 'Second');

    recordingService()->place([$second], 0);

    expect($theirs->position)->toBe(0)
        ->and(freshRecording($theirs)->position)->toBe(0)
        ->and(freshRecording($second)->position)->toBe(0)
        ->and(freshRecording($first)->position)->toBe(1);
});

it("refuses to place recordings from another tenant alongside the current one's", function (): void {
    $mine = recordInTeam($this->firstTeam, 'Mine');
    $theirs = recordInTeam($this->secondTeam, 'Theirs');

    recordInTeam($this->secondTeam, 'Also theirs');

    workIn($this->firstTeam);

    expect(fn () => recordingService()->place([$mine, $theirs], 1))
        ->toThrow(LogicException::class, 'belongs to another tenant')
        ->and(freshRecording($theirs)->position)->toBe(0);
});

it("never shows an item in another tenant's Recycle Bin", function (): void {
    $recycleBin = registerNotesInRecycleBin();

    $theirs = recordInTeam($this->secondTeam);

    recordingService()->archive($theirs);

    workIn($this->firstTeam);

    expect($recycleBin->isVisibleTo($this->user, freshRecording($theirs)))->toBeFalse();
});

it('never touches a recording in another tenant', function (): void {
    Date::setTestNow('2026-11-20 09:00:00');

    $theirs = recordInTeam($this->secondTeam);

    Date::setTestNow('2026-11-20 10:00:00');

    workIn($this->firstTeam);

    recordingService()->touch($theirs->getKey(), Note::class);

    expect(freshRecording($theirs)->updated_at?->toDateTimeString())->toBe('2026-11-20 09:00:00');
});

it('changes recordings when the current tenant\'s key is given as text', function (): void {
    $recording = App::make(Tenancy::class)->runAs((string) $this->firstTeam->getKey(), function (): Recording {
        $recording = recordNote('Before');

        recordNote('Child', $recording);

        recordingService()->revise($recording, ['name' => 'After']);

        return $recording;
    });

    CurrentTeam::$teamKey = (string) $this->firstTeam->getKey();

    recordingService()->archive($recording);

    expect(freshRecording($recording)->isArchived())->toBeTrue()
        ->and(App::make(Tenancy::class)->currentKey())->toBe($this->firstTeam->getKey());
});

it('refuses a current tenant whose key can\'t be one, rather than reaching every tenant', function (): void {
    $theirs = recordInTeam($this->secondTeam);

    CurrentTeam::$teamKey = '';

    recordingService()->archive($theirs);
})
    ->throws(LogicException::class, 'is not a key of');
