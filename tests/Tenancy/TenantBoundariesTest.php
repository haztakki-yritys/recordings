<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Tests\Fixtures\CurrentTeam;

beforeEach(function (): void {
    $this->user = signIn();

    [$this->firstTeam, $this->secondTeam] = createTeamsAndWorkInTheFirst();
});

it("changes a recording's tenant only through the service", function (): void {
    $recording = recordNote();

    $recording->update([
        'team_id' => $this->secondTeam->getKey(),
    ]);
})
    ->throws(LogicException::class, 'only changes through RecordingService, apart from its position');

it('refuses to record under a parent without a current tenant', function (): void {
    $parent = recordNote('Parent');

    CurrentTeam::$teamKey = null;

    recordNote('Lost', $parent);
})
    ->throws(LogicException::class, 'No current tenant is set');

it('never reaches into another tenant when restoring from the Recycle Bin', function (): void {
    $recycleBin = registerNotesInRecycleBin($this->user);

    workIn($this->secondTeam);

    $theirs = recordNote('Theirs');

    recordingService()->archive($theirs);

    workIn($this->firstTeam);

    $mine = recordNote('Mine');

    recordingService()->archive($mine);

    expect($recycleBin->restore(allowedInRecycleBin($this->user, [freshRecording($mine)->identifier(), freshRecording($theirs)->identifier()], 'restore')))->toBe(1)
        ->and(statusOf($mine))->toBe(RecordingStatus::Active)
        ->and(statusOf($theirs))->toBe(RecordingStatus::Archived);
});
