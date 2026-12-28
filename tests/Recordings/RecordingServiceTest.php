<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    signIn();
});

it('creates a recording and a created entry when recording content', function (): void {
    $recording = recordNote('Plan');

    expect($recording->isActive())->toBeTrue()
        ->and($recording->recordableAs(Note::class)->name)->toBe('Plan')
        ->and(actionsInHistoryOf($recording))->toBe([RecordingAction::Created]);
});

it('credits the signed-in person as the creator', function (): void {
    $user = signIn(createUser('Mari'));

    expect(recordNote()->creator_id)->toBe($user->getKey());
});

it('records the change for the person given to recordAs', function (): void {
    $user = createUser('Kaisa');

    $recording = recordingService()->recordAs($user, fn (): Recording => recordNote());

    expect($recording->creator_id)->toBe($user->getKey());
});

it('refuses a change without a creator when one is required', function (): void {
    signOut();

    recordNote();
})
    ->throws(LogicException::class, 'Nobody is set to record this change');

it('allows a change without a creator when the configuration says so', function (): void {
    signOut();

    Config::set('haztakki-recordings.require_creator', false);

    expect(recordNote()->creator_id)->toBeNull();
});

it('records a change with no creator through recordAsSystem', function (): void {
    signOut();

    $recording = recordingService()->recordAsSystem(fn (): Recording => recordNote());

    expect($recording->creator_id)->toBeNull();
});

it('stops applying recordAsSystem after its callback', function (): void {
    signOut();

    recordingService()->recordAsSystem(fn (): Recording => recordNote());

    recordNote();
})
    ->throws(LogicException::class, 'Nobody is set to record this change');

it('saves a new version and keeps the old one when revising content', function (): void {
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

it('changes columns excluded from history in place, and still leaves an entry', function (): void {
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

it('points the recording at an earlier version when rolling back', function (): void {
    $recording = recordNote('Plan');
    $created = latestHistoryEntryOf($recording);

    recordingService()->revise($recording, [
        'name' => 'Better plan',
    ]);

    recordingService()->rollBackTo($recording, $created);

    expect(noteOf($recording)->name)->toBe('Plan')
        ->and(latestHistoryEntryOf($recording)->action)->toBe(RecordingAction::RolledBack);
});

it("refuses to roll back to another recording's entry", function (): void {
    $recording = recordNote();
    $other = recordNote('Other');

    recordingService()->rollBackTo($recording, latestHistoryEntryOf($other));
})
    ->throws(LogicException::class, 'That history entry belongs to another recording.');

it('puts children under their parent with the same root', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);
    $grandchild = recordNote('Grandchild', $child);

    expect($child->isChildOf($parent))->toBeTrue()
        ->and($grandchild->root_id)->toBe($parent->getKey())
        ->and($grandchild->isInSameTreeAs($parent))->toBeTrue();
});

it('carries the subtree of a moved recording to the new root', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');
    $child = recordNote('Child', $first);
    $grandchild = recordNote('Grandchild', $child);

    recordingService()->move($child, $second);

    expect(freshRecording($child)->parent_id)->toBe($second->getKey())
        ->and(freshRecording($grandchild)->root_id)->toBe($second->getKey())
        ->and(latestHistoryEntryOf($child)->action)->toBe(RecordingAction::Moved);
});

it('refuses to move a recording under its own descendant', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->move($parent, $child);
})
    ->throws(LogicException::class);

it('reorders siblings when placing', function (): void {
    $parent = recordNote('Parent');
    $first = recordNote('First', $parent);
    $second = recordNote('Second', $parent);
    $third = recordNote('Third', $parent);

    recordingService()->place([$third], 0);

    $order = Recordings::recordings()
        ->where('parent_id', $parent->getKey())
        ->orderBy('position')
        ->pluck('id')
        ->all();

    expect($order)->toBe([$third->getKey(), $first->getKey(), $second->getKey()]);
});

it('takes an archived subtree out of active queries, and brings it back on restoring', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    $activeCount = Recordings::recordings()
        ->whereKey([$parent->getKey(), $child->getKey()])
        ->count();

    expect($activeCount)->toBe(0)
        ->and(statusOf($child))->toBe(RecordingStatus::Archived)
        ->and(freshRecording($child)->archived_root_id)->toBe($parent->getKey());

    recordingService()->restore($parent);

    expect(statusOf($parent))->toBe(RecordingStatus::Active)
        ->and(statusOf($child))->toBe(RecordingStatus::Active);
});

it('refuses to revise an archived recording', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);

    recordingService()->revise($recording, [
        'name' => 'Changed',
    ]);
})
    ->throws(LogicException::class, 'Archived recordings cannot change.');

it('refuses to restore a child archived with its parent on its own', function (): void {
    $parent = recordNote('Parent');
    $child = recordNote('Child', $parent);

    recordingService()->archive($parent);

    recordingService()->restore(freshRecording($child));
})
    ->throws(LogicException::class, 'archived along with another one');

it('discards an archived recording and recovers it', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);
    recordingService()->discard($recording, 'Not needed');

    expect(statusOf($recording))->toBe(RecordingStatus::Discarded)
        ->and(latestHistoryEntryOf($recording)->payload['reason'] ?? null)->toBe('Not needed');

    recordingService()->recoverDiscarded($recording);

    expect(statusOf($recording))->toBe(RecordingStatus::Archived);
});

it('knows who archived a recording', function (): void {
    $archiver = createUser('Helmi');
    $recording = recordNote();

    recordingService()->recordAs($archiver, fn () => recordingService()->archive($recording));

    expect(freshRecording($recording)->wasArchivedBy($archiver))->toBeTrue();
});

it('adds event details to every entry written inside the callback', function (): void {
    $recording = recordingService()->withEventDetails([
        'source' => 'import',
    ], fn (): Recording => recordNote());

    expect(latestHistoryEntryOf($recording)->payload)->toEqual([
        'source' => 'import',
    ]);
});

it('changes recordings and content only through the service', function (Closure $change): void {
    $recording = recordNote();

    $change($recording);
})
    ->with([
        'creating a recording' => [fn () => Recordings::recordings()->create([])],
        'deleting a recording' => [fn (Recording $recording) => $recording->delete()],
        'changing a recording status' => [fn (Recording $recording) => $recording->update(['status' => RecordingStatus::Archived])],
        'saving content directly' => [fn (Recording $recording) => $recording->recordableAs(Note::class)->update(['name' => 'Sneaky'])],
        'deleting content directly' => [fn (Recording $recording) => $recording->recordableAs(Note::class)->delete()],
        'writing history directly' => [fn (Recording $recording) => Recordings::recordingEvents()->create(['recording_id' => $recording->getKey()])],
    ])
    ->throws(LogicException::class);

it('changes the position in place without the service', function (): void {
    $recording = recordNote();

    $recording->update([
        'position' => 4,
    ]);

    expect(freshRecording($recording)->position)->toBe(4);
});

it('leaves the content unsaved when recording fails', function (): void {
    $note = new Note([
        'name' => 'Plan',
    ]);

    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'recording_events')) {
            throw new RuntimeException('History is down.');
        }
    });

    expect(fn () => recordingService()->record($note))->toThrow(RuntimeException::class)
        ->and($note->exists)->toBeFalse();
});

it('gives history actions translated labels', function (): void {
    expect(RecordingAction::Discarded->label())->toBe('Deleted forever')
        ->and(RecordingAction::LinksChanged->label())->toBe('Links changed');
});

it('marks only the entries that point at content as versions', function (): void {
    $recording = recordNote();

    recordingService()->archive($recording);

    $versionFlags = Recordings::recordingEvents()
        ->where('recording_id', $recording->getKey())
        ->chronologically()
        ->get()
        ->map
        ->isVersion()
        ->all();

    expect($versionFlags)->toBe([true, false]);
});
