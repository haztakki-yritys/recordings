<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Recordings;

beforeEach(function (): void {
    signIn();
});

it('adds new children to the end of their parent', function (): void {
    $parent = recordNote('Parent');

    $first = recordNote('First', $parent);
    $second = recordNote('Second', $parent);

    expect($first->position)->toBe(0)
        ->and($second->position)->toBe(1);
});

it('adds top-level recordings to the end', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    expect($first->position)->toBe(0)
        ->and($second->position)->toBe(1);
});

it('lets a child and its parent reach each other through their relations', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    expect($child->parent?->is($parent))->toBeTrue()
        ->and($parent->children->modelKeys())->toBe([$child->getKey()]);
});

it('finds everything under a root with the tree scope', function (): void {
    $root = recordNote('Root');
    $child = recordNote('Child', $root);
    $grandchild = recordNote('Grandchild', $child);

    recordNote('Elsewhere');

    $inTree = Recordings::recordings()
        ->inTree($root)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($root->root_id)->toBeNull()
        ->and($inTree)->toBe([$child->getKey(), $grandchild->getKey()]);
});

it('puts a moved recording last under its new parent, and records where it came from', function (): void {
    $from = recordNote('From');
    $to = recordNote('To');

    recordNote('Already there', $to);

    $child = recordNote('Moving', $from);
    $staleParent = $child->parent;

    recordingService()->move($child, $to);

    $moved = latestHistoryEntryOf($child);

    expect($staleParent?->is($from))->toBeTrue()
        ->and($child->parent?->is($to))->toBeTrue()
        ->and($child->position)->toBe(1)
        ->and(freshRecording($child)->position)->toBe(1)
        ->and($moved->action)->toBe(RecordingAction::Moved)
        ->and($moved->payload)->toEqual([
            'parent_id' => [
                'from' => $from->getKey(),
                'to' => $to->getKey(),
            ],
        ]);
});

it('moves a recording to the top level', function (): void {
    $child = recordNote('Moving', recordNote('From'));

    recordingService()->move($child, null);

    expect(freshRecording($child)->parent_id)->toBeNull();
});

it('makes a branch moved to the top level the root of its own tree', function (): void {
    $child = recordNote('Moving', recordNote('From'));
    $grandchild = recordNote('Grandchild', $child);

    recordingService()->move($child, null);

    expect(freshRecording($child)->root_id)->toBeNull()
        ->and(freshRecording($grandchild)->root_id)->toBe($child->getKey());
});

it('writes nothing when a recording moves to the parent it already has', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Staying', $parent);

    recordingService()->move($child, $parent);

    expect(actionsInHistoryOf($child))->toBe([RecordingAction::Created]);
});

it('refuses to move a recording into itself', function (): void {
    $recording = recordNote();

    recordingService()->move($recording, $recording);
})
    ->throws(LogicException::class, 'cannot move into itself or anything inside it');

it('fails clearly instead of hanging on a loop already in the tree', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    Recordings::recordings()
        ->whereKey($first->getKey())
        ->update([
            'parent_id' => $second->getKey(),
        ]);

    Recordings::recordings()
        ->whereKey($second->getKey())
        ->update([
            'parent_id' => $first->getKey(),
        ]);

    recordingService()->move(recordNote('Third'), $first->refresh());
})
    ->throws(LogicException::class, 'loops back on itself');

it('refuses to add or move anything under an archived or discarded parent', function (RecordingStatus $status, string $change): void {
    $parent = recordNote('Parent');

    archiveOrDiscard($parent, $status);

    match ($change) {
        'record' => recordNote('Too late', $parent),
        'move' => recordingService()->move(recordNote('Active'), $parent),
    };
})
    ->with([
        'archived' => [RecordingStatus::Archived],
        'discarded' => [RecordingStatus::Discarded],
    ])
    ->with([
        'record',
        'move',
    ])
    ->throws(LogicException::class, 'Nothing can be added to or moved into an archived or discarded recording');

it('still refuses a parent archived after it was loaded', function (string $change): void {
    $parent = recordNote('Parent');

    $loadedEarlier = Recordings::recordings()
        ->findOrFail($parent->getKey());

    recordingService()->archive($parent);

    match ($change) {
        'record' => recordNote('Too late', $loadedEarlier),
        'move' => recordingService()->move(recordNote('Elsewhere'), $loadedEarlier),
    };
})
    ->with([
        'record',
        'move',
    ])
    ->throws(LogicException::class, 'Nothing can be added to or moved into an archived or discarded recording');
