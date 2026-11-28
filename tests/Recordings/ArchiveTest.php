<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Support\Facades\Date;

beforeEach(function (): void {
    $this->user = signIn();
});

function archiveOrDiscard(Recording $recording, string $state): void
{
    recordingService()->archive($recording);

    if ($state === 'discarded') {
        recordingService()->discard($recording);
    }
}

function forceStatusOf(Recording $recording, RecordingStatus $status): void
{
    Recording::query()
        ->withInactive()
        ->whereKey($recording->getKey())
        ->update([
            'status' => $status,
        ]);

    $recording->refresh();
}

test("an archived parent and an archived item's recording can still be reached", function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    expect(freshRecording($child)->parent?->is($parent))->toBeTrue()
        ->and(noteOf($parent)->recording?->is($parent))->toBeTrue();
});

test('archived and discarded recordings cannot change', function (string $state, string $change): void {
    $other = recordNote('Somewhere else');
    $recording = recordNote();
    $created = latestHistoryEntryOf($recording);

    archiveOrDiscard($recording, $state);

    match ($change) {
        'revise' => recordingService()->revise($recording, [
            'name' => 'Changed',
        ]),
        'roll back' => recordingService()->rollBackTo($recording, $created),
        'move' => recordingService()->move($recording, $other),
    };
})
    ->with([
        'archived',
        'discarded',
    ])
    ->with([
        'revise',
        'roll back',
        'move',
    ])
    ->throws(LogicException::class, 'recordings cannot change');

test('archiving writes one history entry for the whole group', function (): void {
    Date::setTestNow('2026-11-20 15:00:00');

    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    $archived = latestHistoryEntryOf($parent);

    $entryCount = RecordingEvent::query()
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

test('an item archived earlier keeps its own group and stays archived when its parent is restored', function (): void {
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

test('restoring clears the group and records the change', function (): void {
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

test('an archived or discarded recording cannot be archived again', function (string $state): void {
    $recording = recordNote();

    archiveOrDiscard($recording, $state);

    recordingService()->archive($recording);
})
    ->with([
        'archived',
        'discarded',
    ])
    ->throws(LogicException::class, 'recordings cannot change');

test('only archived recordings can be restored or discarded', function (string $change): void {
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

test('a child archived with its parent cannot be discarded on its own', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    recordingService()->discard(freshRecording($child));
})
    ->throws(LogicException::class, 'archived along with another one');

test('an item cannot be restored while the item it belongs to is archived', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Archived on its own', $parent);

    recordingService()->archive($child);
    recordingService()->archive($parent);

    recordingService()->restore($child);
})
    ->throws(LogicException::class, 'Restore the item this one belongs to first');

test('discarding moves the whole archived group to discarded with a reason', function (): void {
    Date::setTestNow('2026-11-20 16:00:00');

    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);
    recordingService()->discard($parent, 'Duplicate');

    $discarded = latestHistoryEntryOf($parent);

    $stillArchived = Recording::query()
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

test('recovering a discarded group puts it back in the archive instead of making it active', function (): void {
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

test('only discarded recordings can be recovered', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);

    recordingService()->recoverDiscarded($recording);
})
    ->throws(LogicException::class, 'Only discarded recordings can be recovered');

test('archiving reaches every level of the tree and an item archived earlier keeps its own children', function (): void {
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

test('discarding takes groups archived inside it along and recovering returns them to their own groups', function (): void {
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

test('the archive date survives discarding and recovery and restoring clears it', function (): void {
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

test('every status change is recorded as the person who made it', function (): void {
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

test('a recording loaded as part of a list keeps its loaded content after archiving', function (): void {
    recordNote('First');
    recordNote('Second');

    $listed = Recording::query()
        ->orderBy('id')
        ->with('recordable')
        ->get()
        ->firstOrFail();

    recordingService()->archive($listed);

    expect($listed->recordableAs(Note::class)->name)->toBe('First')
        ->and($listed->isArchived())->toBeTrue();
});

test('a discarded recording must be recovered before anything else', function (string $change, string $message): void {
    $recording = recordNote();

    archiveOrDiscard($recording, 'discarded');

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

test('a group discarded along with its parent cannot be recovered on its own', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Archived on its own', $parent);

    recordingService()->archive($child);
    recordingService()->archive($parent);
    recordingService()->discard($parent);

    recordingService()->recoverDiscarded(freshRecording($child));
})
    ->throws(LogicException::class, 'Recover the item this one belongs to first');

test('an item whose parent is discarded must wait for the parent to be recovered', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Archived on its own', $parent);

    recordingService()->archive($child);
    recordingService()->archive($parent);

    forceStatusOf($parent, RecordingStatus::Discarded);

    recordingService()->restore($child);
})
    ->throws(LogicException::class, 'Recover the item this one belongs to first');

test('a member of a discarded group cannot be recovered on its own', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);
    recordingService()->discard($parent);

    recordingService()->recoverDiscarded(freshRecording($child));
})
    ->throws(LogicException::class, 'archived along with another one');

test('archiving or discarding a tree that loops back on itself fails clearly', function (string $change): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    if ($change === 'discard') {
        recordingService()->archive($parent);
    }

    Recording::query()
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
