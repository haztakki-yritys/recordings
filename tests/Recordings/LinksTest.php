<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Links\RecordingLink;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Services\RecordingLinkService;
use Haztakki\Recordings\Services\RecordingPurgeService;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    signIn();

    linkService()->define('note.tags', new RecordingLink(
        from: Note::class,
        to: Tag::class,
        table: 'note_tag',
        fromColumn: 'note_id',
        toColumn: 'tag_id',
        where: ['role' => 'label'],
    ));
});

function linkService(): RecordingLinkService
{
    return App::make(RecordingLinkService::class);
}

function recordTag(string $name): Recording
{
    return recordingService()->record(new Tag([
        'name' => $name,
    ]));
}

/**
 * @return list<string>
 */
function tagNamesOf(Recording $note): array
{
    return linkService()->linked('note.tags', $note)
        ->get()
        ->map(fn (Recording $tag): string => $tag->recordableAs(Tag::class)->name)
        ->sort()
        ->values()
        ->all();
}

test('syncing links adds and removes pivot rows', function (): void {
    $note = recordNote();
    $urgent = recordTag('Urgent');
    $later = recordTag('Later');

    linkService()->sync('note.tags', $note, [$urgent->getKey(), $later->getKey()]);
    linkService()->sync('note.tags', $note, [$later->getKey()]);

    expect(tagNamesOf($note))->toBe(['Later']);
});

test('links survive a new version on either side', function (): void {
    $note = recordNote();
    $tag = recordTag('Urgent');

    linkService()->sync('note.tags', $note, [$tag->getKey()]);

    recordingService()->revise($note, [
        'name' => 'Renamed',
    ]);

    recordingService()->revise($tag, [
        'name' => 'Very urgent',
    ]);

    expect(tagNamesOf($note))->toBe(['Very urgent']);
});

test('each change to links is written to history by name', function (): void {
    $note = recordNote();
    $tag = recordTag('Urgent');

    linkService()->sync('note.tags', $note, [$tag->getKey()]);

    $entry = latestHistoryEntryOf($note);

    expect($entry->action)->toBe(RecordingAction::LinksChanged)
        ->and($entry->payload)->toEqual([
            'link' => 'note.tags',
            'added' => [$tag->getKey()],
            'removed' => [],
        ]);
});

test('syncing the same links again writes no history', function (): void {
    $note = recordNote();
    $tag = recordTag('Urgent');

    linkService()->sync('note.tags', $note, [$tag->getKey()]);
    linkService()->sync('note.tags', $note, [$tag->getKey()]);

    expect(actionsInHistoryOf($note))->toBe([RecordingAction::Created, RecordingAction::LinksChanged]);
});

test('only recordings of the declared type can be linked', function (): void {
    $note = recordNote();

    linkService()->sync('note.tags', $note, [recordNote('Not a tag')->getKey()]);
})
    ->throws(LogicException::class, 'can be linked');

test('a link is only used from its declared type', function (): void {
    linkService()->sync('note.tags', recordTag('Urgent'), []);
})
    ->throws(LogicException::class, 'cannot use a link');

test('links can be loaded for many recordings at once and counted', function (): void {
    $first = recordNote('First');
    $second = recordNote('Second');
    $tag = recordTag('Urgent');

    linkService()->sync('note.tags', $first, [$tag->getKey()]);

    $linked = linkService()->linkedToEach('note.tags', [$first, $second]);

    $counts = linkService()->withCount('note.tags', Recording::query()->ofType(Note::class), 'tags_count')
        ->orderBy('id')
        ->pluck('tags_count')
        ->all();

    expect($linked[$first->getKey()]->modelKeys())->toBe([$tag->getKey()])
        ->and($linked[$second->getKey()])->toBeEmpty()
        ->and($counts)->toEqual([1, 0]);
});

test('fixed values keep two links over one table apart', function (): void {
    linkService()->define('note.blockers', new RecordingLink(
        from: Note::class,
        to: Tag::class,
        table: 'note_tag',
        fromColumn: 'note_id',
        toColumn: 'tag_id',
        where: ['role' => 'blocker'],
    ));

    $note = recordNote();
    $tag = recordTag('Waiting');

    linkService()->sync('note.blockers', $note, [$tag->getKey()]);

    expect(tagNamesOf($note))->toBe([])
        ->and(DB::table('note_tag')->value('role'))->toBe('blocker');
});

test('an unknown link name is refused', function (): void {
    linkService()->linked('note.nothing', recordNote());
})
    ->throws(LogicException::class, 'No recording link named [note.nothing] is defined.');

test('links cannot change on an archived recording', function (): void {
    $note = recordNote();
    $tag = recordTag('Urgent');

    recordingService()->archive($note);

    expect(fn () => linkService()->sync('note.tags', freshRecording($note), [$tag->getKey()]))
        ->toThrow(LogicException::class, 'Archived recordings cannot change')
        ->and(DB::table('note_tag')->count())->toBe(0);
});

test('link counts only include the recordings the link lists', function (): void {
    $note = recordNote();
    $kept = recordTag('Urgent');
    $archived = recordTag('Later');

    linkService()->sync('note.tags', $note, [$kept->getKey(), $archived->getKey()]);

    recordingService()->archive($archived);

    $count = linkService()->withCount('note.tags', Recording::query()->ofType(Note::class), 'tags_count')
        ->value('tags_count');

    expect((int) $count)->toBe(count(tagNamesOf($note)))
        ->and((int) $count)->toBe(1);
});

test('links cannot change while the recording has unsaved changes', function (): void {
    $note = recordNote();
    $urgent = recordTag('Urgent');

    $note->forceFill([
        'position' => 5,
    ]);

    expect(fn () => linkService()->sync('note.tags', $note, [$urgent->getKey()]))
        ->toThrow(LogicException::class, 'unsaved changes')
        ->and($note->position)->toBe(5)
        ->and(tagNamesOf($note))->toBe([]);
});

test('syncing leaves links to archived recordings for when they are restored', function (): void {
    $note = recordNote();
    $kept = recordTag('Urgent');
    $archived = recordTag('Later');

    linkService()->sync('note.tags', $note, [$kept->getKey(), $archived->getKey()]);

    recordingService()->archive($archived);

    linkService()->sync('note.tags', freshRecording($note), linkService()->linked('note.tags', $note)->pluck('id')->all());

    recordingService()->restore(freshRecording($archived));

    expect(tagNamesOf($note))->toBe(['Later', 'Urgent']);
});

test('purging removes the links on both sides of the purged recordings', function (): void {
    $note = recordNote();
    $other = recordNote('Other');
    $purgedTag = recordTag('Gone');
    $keptTag = recordTag('Kept');

    linkService()->sync('note.tags', $note, [$purgedTag->getKey(), $keptTag->getKey()]);
    linkService()->sync('note.tags', $other, [$keptTag->getKey()]);

    foreach ([$purgedTag, $other] as $recording) {
        recordingService()->archive($recording);
        recordingService()->discard($recording);

        App::make(RecordingPurgeService::class)->purge(freshRecording($recording));
    }

    expect(tagNamesOf($note))->toBe(['Kept'])
        ->and(DB::table('note_tag')->count())->toBe(1);
});
