<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    signIn();
});

test('recording content creates a recording and a created entry', function (): void {
    $recording = recordNote('Plan');

    expect($recording->isActive())->toBeTrue()
        ->and($recording->uuid)->toBeString()
        ->and($recording->recordableAs(Note::class)->name)->toBe('Plan')
        ->and(actionsInHistoryOf($recording))->toBe([RecordingAction::Created]);
});

test('the creator is the signed-in person', function (): void {
    $user = signIn(createUser('Mari'));

    expect(recordNote()->creator_id)->toBe($user->getKey());
});

test('recordAs records the change for the given person', function (): void {
    $user = createUser('Kaisa');

    $recording = recordingService()->recordAs($user, fn (): Recording => recordNote());

    expect($recording->creator_id)->toBe($user->getKey());
});

test('a change without a creator is refused when one is required', function (): void {
    Auth::logout();

    recordNote();
})
    ->throws(LogicException::class, 'Nobody is set to record this change');

test('a change without a creator is allowed when the config says so', function (): void {
    Auth::logout();

    Config::set('haztakki-recordings.require_creator', false);

    expect(recordNote()->creator_id)->toBeNull();
});

test('recordAsSystem records a change with no creator', function (): void {
    Auth::logout();

    $recording = recordingService()->recordAsSystem(fn (): Recording => recordNote());

    expect($recording->creator_id)->toBeNull();
});

test('recordAsSystem stops applying after its callback', function (): void {
    Auth::logout();

    recordingService()->recordAsSystem(fn (): Recording => recordNote());

    recordNote();
})
    ->throws(LogicException::class, 'Nobody is set to record this change');

test('revising content saves a new version and keeps the old one', function (): void {
    $recording = recordNote('Plan');
    $firstVersionKey = $recording->recordable_id;

    recordingService()->revise($recording, [
        'name' => 'Better plan',
    ]);

    expect(noteOf($recording)->name)->toBe('Better plan')
        ->and($recording->recordable_id)->not->toBe($firstVersionKey)
        ->and(Note::query()->find($firstVersionKey)?->name)->toBe('Plan')
        ->and(actionsInHistoryOf($recording))->toBe([RecordingAction::Created, RecordingAction::Updated]);
});

test('columns excluded from history change in place and still leave an entry', function (): void {
    $recording = recordNote();
    $versionKey = $recording->recordable_id;

    recordingService()->revise($recording, [
        'view_count' => 5,
    ]);

    expect($recording->recordable_id)->toBe($versionKey)
        ->and(noteOf($recording)->view_count)->toBe(5)
        ->and(latestHistoryEntryOf($recording)->payload)->toEqual([
            'changes' => [
                'view_count' => [
                    'from' => 0,
                    'to' => 5,
                ],
            ],
        ]);
});

test('rolling back points the recording at an earlier version', function (): void {
    $recording = recordNote('Plan');
    $created = latestHistoryEntryOf($recording);

    recordingService()->revise($recording, [
        'name' => 'Better plan',
    ]);

    recordingService()->rollBackTo($recording, $created);

    expect(noteOf($recording)->name)->toBe('Plan')
        ->and(latestHistoryEntryOf($recording)->action)->toBe(RecordingAction::RolledBack);
});

test("rolling back to another recording's entry is refused", function (): void {
    $recording = recordNote();
    $other = recordNote('Other');

    recordingService()->rollBackTo($recording, latestHistoryEntryOf($other));
})
    ->throws(LogicException::class, 'That history entry belongs to another recording.');

test('children sit under their parent and share its root', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);
    $grandchild = recordNote('Grandchild', $child);

    expect($child->isChildOf($parent))->toBeTrue()
        ->and($grandchild->root_id)->toBe($parent->getKey())
        ->and($grandchild->isInSameTreeAs($parent))->toBeTrue();
});

test('moving a recording carries its subtree to the new root', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');
    $child = recordNote('Child', $first);
    $grandchild = recordNote('Grandchild', $child);

    recordingService()->move($child, $second);

    expect(freshRecording($child)->parent_id)->toBe($second->getKey())
        ->and(freshRecording($grandchild)->root_id)->toBe($second->getKey())
        ->and(latestHistoryEntryOf($child)->action)->toBe(RecordingAction::Moved);
});

test('a recording cannot move under its own descendant', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->move($parent, $child);
})
    ->throws(LogicException::class);

test('placing reorders siblings', function (): void {
    $parent = recordNote('Parent');
    $first = recordNote('First', $parent);
    $second = recordNote('Second', $parent);
    $third = recordNote('Third', $parent);

    recordingService()->place([$third], 0);

    $order = Recording::query()
        ->where('parent_id', $parent->getKey())
        ->orderBy('position')
        ->pluck('id')
        ->all();

    expect($order)->toBe([$third->getKey(), $first->getKey(), $second->getKey()]);
});

test('archiving takes the subtree out of active queries and restoring brings it back', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    expect(Recording::query()->whereKey([$parent->getKey(), $child->getKey()])->count())->toBe(0)
        ->and(statusOf($child))->toBe(RecordingStatus::Archived)
        ->and(freshRecording($child)->archived_root_id)->toBe($parent->getKey());

    recordingService()->restore($parent);

    expect(statusOf($parent))->toBe(RecordingStatus::Active)
        ->and(statusOf($child))->toBe(RecordingStatus::Active);
});

test('archived recordings cannot be revised', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);

    recordingService()->revise($recording, [
        'name' => 'Changed',
    ]);
})
    ->throws(LogicException::class, 'Archived recordings cannot change.');

test('a child archived with its parent cannot be restored on its own', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    recordingService()->restore(freshRecording($child));
})
    ->throws(LogicException::class, 'archived along with another one');

test('discarding an archived recording and recovering it', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);
    recordingService()->discard($recording, 'Not needed');

    expect(statusOf($recording))->toBe(RecordingStatus::Discarded)
        ->and(latestHistoryEntryOf($recording)->payload['reason'] ?? null)->toBe('Not needed');

    recordingService()->recoverDiscarded($recording);

    expect(statusOf($recording))->toBe(RecordingStatus::Archived);
});

test('the person who archived a recording is known', function (): void {
    $archiver = createUser('Helmi');
    $recording = recordNote();

    recordingService()->recordAs($archiver, fn () => recordingService()->archive($recording));

    expect(freshRecording($recording)->wasArchivedBy($archiver))->toBeTrue();
});

test('event details are added to every entry written inside the callback', function (): void {
    $recording = recordingService()->withEventDetails([
        'source' => 'import',
    ], fn (): Recording => recordNote());

    expect(latestHistoryEntryOf($recording)->payload)->toEqual([
        'source' => 'import',
    ]);
});

test('recordings and content only change through the service', function (Closure $change): void {
    $recording = recordNote();

    $change($recording);
})
    ->with([
        'creating a recording' => [fn () => Recording::query()->create([])],
        'deleting a recording' => [fn (Recording $recording) => $recording->delete()],
        'changing a recording status' => [fn (Recording $recording) => $recording->update(['status' => RecordingStatus::Archived])],
        'saving content directly' => [fn (Recording $recording) => $recording->recordableAs(Note::class)->update(['name' => 'Sneaky'])],
        'deleting content directly' => [fn (Recording $recording) => $recording->recordableAs(Note::class)->delete()],
        'writing history directly' => [fn (Recording $recording) => RecordingEvent::query()->create(['recording_id' => $recording->getKey()])],
    ])
    ->throws(LogicException::class);

test('position changes in place without the service', function (): void {
    $recording = recordNote();

    $recording->update([
        'position' => 4,
    ]);

    expect(freshRecording($recording)->position)->toBe(4);
});

test('a failed record leaves the content unsaved', function (): void {
    $note = new Note([
        'name' => 'Plan',
    ]);

    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'recording_events')) {
            throw new RuntimeException('History is down.');
        }
    });

    expect(fn () => recordingService()->record($note))->toThrow(RuntimeException::class)
        ->and($note->exists)->toBeFalse();
});

test('history actions have translated labels', function (): void {
    expect(RecordingAction::Discarded->label())->toBe('Deleted forever')
        ->and(RecordingAction::LinksChanged->label())->toBe('Links changed');
});

test('version entries are the ones that point at content', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);

    expect(RecordingEvent::query()->where('recording_id', $recording->getKey())->chronologically()->get()->map->isVersion()->all())
        ->toBe([true, false]);
});
