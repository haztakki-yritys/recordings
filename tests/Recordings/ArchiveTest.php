<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Support\Facades\Date;

beforeEach(function (): void {
    $this->user = signIn();
});

function forceStatusOf(Recording $recording, RecordingStatus $status): void
{
    Recordings::recordings()
        ->withInactive()
        ->whereKey($recording->getKey())
        ->update([
            'status' => $status,
        ]);

    $recording->refresh();
}

it("still reaches an archived parent and an archived item's recording", function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    expect(freshRecording($child)->parent?->is($parent))->toBeTrue()
        ->and(noteOf($parent)->recording?->is($parent))->toBeTrue();
});

it('refuses to change an archived or discarded recording', function (RecordingStatus $status, string $change): void {
    $other = recordNote('Somewhere else');
    $recording = recordNote();
    $created = latestHistoryEntryOf($recording);

    archiveOrDiscard($recording, $status);

    match ($change) {
        'revise' => recordingService()->revise($recording, [
            'name' => 'Changed',
        ]),
        'roll back' => recordingService()->rollBackTo($recording, $created),
        'move' => recordingService()->move($recording, $other),
    };
})
    ->with([
        'archived' => [RecordingStatus::Archived],
        'discarded' => [RecordingStatus::Discarded],
    ])
    ->with([
        'revise',
        'roll back',
        'move',
    ])
    ->throws(LogicException::class, 'recordings cannot change');

it('writes one history entry for a whole archived group', function (): void {
    Date::setTestNow('2026-11-20 15:00:00');

    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    $archived = latestHistoryEntryOf($parent);

    $entryCount = Recordings::recordingEvents()
        ->count();

    expect($parent->isArchived())->toBeTrue()
        ->and($parent->archived_root_id)->toBe($parent->getKey())
        ->and($archived->action)->toBe(RecordingAction::Archived)
        ->and($archived->creator_id)->toBe($this->user->getKey())
        ->and($archived->payload)->toEqual([
            'status' => [
                'from' => 'active',
                'to' => 'archived',
            ],
        ])
        ->and(freshRecording($child)->archived_at?->toDateTimeString())->toBe('2026-11-20 15:00:00')
        ->and($entryCount)->toBe(3);
});

it('keeps an item archived earlier in its own group, and archived when its parent is restored', function (): void {
    $parent = recordNote('Parent');
    $kept = recordNote('Kept', $parent);
    $archivedEarlier = recordNote('Archived on its own', $parent);

    recordingService()->archive($archivedEarlier);
    recordingService()->archive($parent);

    expect(freshRecording($archivedEarlier)->archived_root_id)->toBe($archivedEarlier->getKey());

    recordingService()->restore($parent);

    expect(statusOf($kept))->toBe(RecordingStatus::Active)
        ->and(freshRecording($kept)->archived_root_id)->toBeNull()
        ->and(freshRecording($kept)->archived_at)->toBeNull()
        ->and(statusOf($archivedEarlier))->toBe(RecordingStatus::Archived);
});

it('clears the group and records the change when restoring', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);
    recordingService()->restore($parent);

    $restored = latestHistoryEntryOf($parent);

    expect($parent->isActive())->toBeTrue()
        ->and($parent->archived_root_id)->toBeNull()
        ->and(freshRecording($child)->archived_root_id)->toBeNull()
        ->and($restored->action)->toBe(RecordingAction::Restored)
        ->and($restored->payload)->toEqual([
            'status' => [
                'from' => 'archived',
                'to' => 'active',
            ],
        ]);
});

it('refuses to archive an archived or discarded recording again', function (RecordingStatus $status): void {
    $recording = recordNote();

    archiveOrDiscard($recording, $status);

    recordingService()->archive($recording);
})
    ->with([
        'archived' => [RecordingStatus::Archived],
        'discarded' => [RecordingStatus::Discarded],
    ])
    ->throws(LogicException::class, 'recordings cannot change');

it('restores or discards only archived recordings', function (string $change): void {
    $recording = recordNote();

    match ($change) {
        'restore' => recordingService()->restore($recording),
        'discard' => recordingService()->discard($recording),
    };
})
    ->with([
        'restore',
        'discard',
    ])
    ->throws(LogicException::class, 'Only archived recordings can be restored or discarded');

it('refuses to discard a child archived with its parent on its own', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    recordingService()->discard(freshRecording($child));
})
    ->throws(LogicException::class, 'archived along with another one');

it('refuses to restore an item while the item it belongs to is archived', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Archived on its own', $parent);

    recordingService()->archive($child);
    recordingService()->archive($parent);

    recordingService()->restore($child);
})
    ->throws(LogicException::class, 'Restore the item this one belongs to first');

it('moves a whole archived group to discarded with a reason', function (): void {
    Date::setTestNow('2026-11-20 16:00:00');

    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);
    recordingService()->discard($parent, 'Duplicate');

    $discarded = latestHistoryEntryOf($parent);

    $stillArchived = Recordings::recordings()
        ->onlyArchived()
        ->count();

    expect($parent->isDiscarded())->toBeTrue()
        ->and($parent->archived_root_id)->toBe($parent->getKey())
        ->and($stillArchived)->toBe(0)
        ->and(statusOf($child))->toBe(RecordingStatus::Discarded)
        ->and(freshRecording($child)->discarded_at?->toDateTimeString())->toBe('2026-11-20 16:00:00')
        ->and($discarded->action)->toBe(RecordingAction::Discarded)
        ->and($discarded->payload)->toEqual([
            'status' => [
                'from' => 'archived',
                'to' => 'discarded',
            ],
            'reason' => 'Duplicate',
        ]);
});

it('puts a recovered group back in the archive instead of making it active', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);
    recordingService()->discard($parent);
    recordingService()->recoverDiscarded($parent);

    $recovered = latestHistoryEntryOf($parent);

    expect($parent->isArchived())->toBeTrue()
        ->and($parent->discarded_at)->toBeNull()
        ->and(statusOf($child))->toBe(RecordingStatus::Archived)
        ->and(freshRecording($child)->discarded_at)->toBeNull()
        ->and($recovered->action)->toBe(RecordingAction::Recovered)
        ->and($recovered->payload)->toEqual([
            'status' => [
                'from' => 'discarded',
                'to' => 'archived',
            ],
        ]);
});

it('recovers only discarded recordings', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);

    recordingService()->recoverDiscarded($recording);
})
    ->throws(LogicException::class, 'Only discarded recordings can be recovered');

it('archives every level of the tree, and lets an item archived earlier keep its own children', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);
    $grandchild = recordNote('Grandchild', $child);
    $separate = recordNote('Archived on its own', $parent);
    $separateGrandchild = recordNote('Separate grandchild', $separate);

    recordingService()->archive($separate);
    recordingService()->archive($parent);

    expect(statusOf($grandchild))->toBe(RecordingStatus::Archived)
        ->and(freshRecording($grandchild)->archived_root_id)->toBe($parent->getKey())
        ->and(statusOf($separateGrandchild))->toBe(RecordingStatus::Archived)
        ->and(freshRecording($separateGrandchild)->archived_root_id)->toBe($separate->getKey());
});

it('discards the groups archived inside a group along with it, and recovers them into their own groups', function (): void {
    $parent = recordNote('Parent');
    $separate = recordNote('Archived on its own', $parent);
    $separateGrandchild = recordNote('Separate grandchild', $separate);

    recordingService()->archive($separate);
    recordingService()->archive($parent);
    recordingService()->discard($parent);

    $discarded = latestHistoryEntryOf($parent);

    expect(statusOf($separateGrandchild))->toBe(RecordingStatus::Discarded)
        ->and(freshRecording($separateGrandchild)->archived_root_id)->toBe($separate->getKey())
        ->and($discarded->payload)->toEqual([
            'status' => [
                'from' => 'archived',
                'to' => 'discarded',
            ],
            'nested_groups' => [$separate->getKey()],
        ]);

    recordingService()->recoverDiscarded($parent);

    expect(statusOf($separateGrandchild))->toBe(RecordingStatus::Archived)
        ->and(freshRecording($separateGrandchild)->archived_root_id)->toBe($separate->getKey())
        ->and(freshRecording($separateGrandchild)->discarded_at)->toBeNull();
});

it('keeps the archive date through discarding and recovery, and clears it on restoring', function (): void {
    $recording = recordNote();

    Date::setTestNow('2026-11-20 09:00:00');

    recordingService()->archive($recording);

    Date::setTestNow('2026-11-20 10:00:00');

    recordingService()->discard($recording);

    expect($recording->archived_at?->toDateTimeString())->toBe('2026-11-20 09:00:00')
        ->and($recording->discarded_at?->toDateTimeString())->toBe('2026-11-20 10:00:00');

    recordingService()->recoverDiscarded($recording);

    expect($recording->archived_at?->toDateTimeString())->toBe('2026-11-20 09:00:00');

    recordingService()->restore($recording);

    expect($recording->archived_at)->toBeNull();
});

it('records every status change as the person who made it', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);
    recordingService()->discard($recording);
    recordingService()->recoverDiscarded($recording);
    recordingService()->restore($recording);

    $creatorKeys = $recording->events()
        ->pluck('creator_id')
        ->unique()
        ->values()
        ->all();

    expect($creatorKeys)->toBe([$this->user->getKey()]);
});

it('keeps the loaded content of a recording from a list after archiving it', function (): void {
    recordNote('First');
    recordNote('Second');

    $listed = Recordings::recordings()
        ->orderBy('id')
        ->with('recordable')
        ->get()
        ->firstOrFail();

    recordingService()->archive($listed);

    expect($listed->recordableAs(Note::class)->name)->toBe('First')
        ->and($listed->isArchived())->toBeTrue();
});

it('requires a discarded recording to be recovered before anything else', function (string $change, string $message): void {
    $recording = recordNote();

    archiveOrDiscard($recording, RecordingStatus::Discarded);

    expect(fn () => match ($change) {
        'archive' => recordingService()->archive($recording),
        'restore' => recordingService()->restore($recording),
        'discard' => recordingService()->discard($recording),
    })->toThrow(LogicException::class, $message);
})
    ->with([
        'archive' => ['archive', 'Discarded recordings cannot change. Recover them first'],
        'restore' => ['restore', 'Discarded recordings must be recovered first'],
        'discard' => ['discard', 'Discarded recordings must be recovered first'],
    ]);

it('refuses to recover a group discarded along with its parent on its own', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Archived on its own', $parent);

    recordingService()->archive($child);
    recordingService()->archive($parent);
    recordingService()->discard($parent);

    recordingService()->recoverDiscarded(freshRecording($child));
})
    ->throws(LogicException::class, 'Recover the item this one belongs to first');

it('makes an item whose parent is discarded wait for the parent to be recovered', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Archived on its own', $parent);

    recordingService()->archive($child);
    recordingService()->archive($parent);

    forceStatusOf($parent, RecordingStatus::Discarded);

    recordingService()->restore($child);
})
    ->throws(LogicException::class, 'Recover the item this one belongs to first');

it('refuses to recover a member of a discarded group on its own', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);
    recordingService()->discard($parent);

    recordingService()->recoverDiscarded(freshRecording($child));
})
    ->throws(LogicException::class, 'archived along with another one');

it('fails clearly when archiving or discarding a tree that loops back on itself', function (string $change): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    if ($change === 'discard') {
        recordingService()->archive($parent);
    }

    Recordings::recordings()
        ->withInactive()
        ->whereKey($parent->getKey())
        ->update([
            'parent_id' => $child->getKey(),
        ]);

    $parent->refresh();

    match ($change) {
        'archive' => recordingService()->archive($parent),
        'discard' => recordingService()->discard($parent),
    };
})
    ->with([
        'archive',
        'discard',
    ])
    ->throws(LogicException::class, 'loops back on itself');
