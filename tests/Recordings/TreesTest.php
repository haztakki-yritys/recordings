<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Models\Recording;

beforeEach(function (): void {
    signIn();
});

function takeParentOutOfUse(Recording $parent, string $state): void
{
    recordingService()->archive($parent);

    if ($state === 'discarded') {
        recordingService()->discard($parent);
    }
}

test('new children are added to the end of their parent', function (): void {
    $parent = recordNote('Parent');

    $first = recordNote('First', $parent);
    $second = recordNote('Second', $parent);

    expect($first->position)->toBe(0)
        ->and($second->position)->toBe(1);
});

test('top-level recordings are added to the end', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    expect($first->position)->toBe(0)
        ->and($second->position)->toBe(1);
});

test('a child and its parent reach each other through their relations', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    expect($child->parent?->is($parent))->toBeTrue()
        ->and($parent->children->modelKeys())->toBe([$child->getKey()]);
});

test('the tree scope finds everything under a root', function (): void {
    $root = recordNote('Root');
    $child = recordNote('Child', $root);
    $grandchild = recordNote('Grandchild', $child);

    recordNote('Elsewhere');

    $inTree = Recording::query()
        ->inTree($root)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($root->root_id)->toBeNull()
        ->and($inTree)->toBe([$child->getKey(), $grandchild->getKey()]);
});

test('moving a recording puts it last under its new parent and records where it came from', function (): void {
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

test('a recording can move to the top level', function (): void {
    $child = recordNote('Moving', recordNote('From'));

    recordingService()->move($child, null);

    expect(freshRecording($child)->parent_id)->toBeNull();
});

test('a branch moved to the top level becomes the root of its own tree', function (): void {
    $child = recordNote('Moving', recordNote('From'));
    $grandchild = recordNote('Grandchild', $child);

    recordingService()->move($child, null);

    expect(freshRecording($child)->root_id)->toBeNull()
        ->and(freshRecording($grandchild)->root_id)->toBe($child->getKey());
});

test('moving a recording to the parent it already has writes nothing', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Staying', $parent);

    recordingService()->move($child, $parent);

    expect(actionsInHistoryOf($child))->toBe([RecordingAction::Created]);
});

test('a recording cannot move into itself', function (): void {
    $recording = recordNote();

    recordingService()->move($recording, $recording);
})
    ->throws(LogicException::class, 'cannot move into itself or anything inside it');

test('a loop already in the tree fails clearly instead of hanging', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');

    Recording::query()
        ->whereKey($first->getKey())
        ->update([
            'parent_id' => $second->getKey(),
        ]);

    Recording::query()
        ->whereKey($second->getKey())
        ->update([
            'parent_id' => $first->getKey(),
        ]);

    recordingService()->move(recordNote('Third'), $first->refresh());
})
    ->throws(LogicException::class, 'loops back on itself');

test('nothing can be added to or moved under an archived or discarded parent', function (string $state, string $change): void {
    $parent = recordNote('Parent');

    takeParentOutOfUse($parent, $state);

    match ($change) {
        'record' => recordNote('Too late', $parent),
        'move' => recordingService()->move(recordNote('Active'), $parent),
    };
})
    ->with([
        'archived',
        'discarded',
    ])
    ->with([
        'record',
        'move',
    ])
    ->throws(LogicException::class, 'Nothing can be added to or moved into an archived or discarded recording');

test('a parent archived after it was loaded is still refused', function (string $change): void {
    $parent = recordNote('Parent');

    $loadedEarlier = Recording::query()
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
