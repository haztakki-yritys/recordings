<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tests\Fixtures\CurrentTeam;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\Team;
use Illuminate\Support\Facades\App;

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

    makeCurrentTeam($this->firstTeam);
});

function makeCurrentTeam(Team $team): void
{
    CurrentTeam::$teamKey = $team->getKey();
}

test("a recording's tenant only changes through the service", function (): void {
    $recording = recordNote();

    $recording->update([
        'team_id' => $this->secondTeam->getKey(),
    ]);
})
    ->throws(LogicException::class, 'only changes through RecordingService, apart from its position');

test('recording under a parent without a current tenant is refused', function (): void {
    $parent = recordNote('Parent');

    CurrentTeam::$teamKey = null;

    recordNote('Lost', $parent);
})
    ->throws(LogicException::class, 'No current tenant is set');

test('restoring from the Recycle Bin never reaches into another tenant', function (): void {
    NotePolicy::$restorerKeys = [$this->user->getKey()];

    $recycleBin = App::make(RecycleBinService::class);

    $recycleBin->register(Note::class, 'Note');

    makeCurrentTeam($this->secondTeam);

    $theirs = recordNote('Theirs');

    recordingService()->archive($theirs);

    makeCurrentTeam($this->firstTeam);

    $mine = recordNote('Mine');

    recordingService()->archive($mine);

    expect($recycleBin->restore($this->user, [freshRecording($mine)->identifier(), freshRecording($theirs)->identifier()]))->toBe(1)
        ->and(statusOf($mine))->toBe(RecordingStatus::Active)
        ->and(statusOf($theirs))->toBe(RecordingStatus::Archived);
});
