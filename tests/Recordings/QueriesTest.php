<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    signIn();
});

/**
 * @param  Builder<Recording>  $query
 * @return list<string>
 */
function noteNamesFrom(Builder $query): array
{
    return $query->with('recordable')
        ->orderBy('id')
        ->get()
        ->map(fn (Recording $recording): string => $recording->recordableAs(Note::class)->name)
        ->values()
        ->all();
}

test('archived and discarded recordings are hidden unless asked for', function (): void {
    recordNote('Active');

    recordingService()->archive(recordNote('Archived'));

    $discarded = recordNote('Discarded');

    recordingService()->archive($discarded);
    recordingService()->discard($discarded);

    expect(noteNamesFrom(Recording::query()))->toBe(['Active'])
        ->and(noteNamesFrom(Recording::query()
            ->withInactive()))->toBe(['Active', 'Archived', 'Discarded'])
        ->and(noteNamesFrom(Recording::query()
            ->onlyArchived()))->toBe(['Archived'])
        ->and(noteNamesFrom(Recording::query()
            ->onlyDiscarded()))->toBe(['Discarded']);
});

test('a typed query returns only recordings of that type', function (): void {
    recordNote('First');

    recordingService()->record(new Tag([
        'name' => 'A different type',
    ]));

    recordNote('Second');

    expect(noteNamesFrom(Recording::query()
        ->ofType(Note::class)))->toBe(['First', 'Second']);
});

test('content is filtered through the current version only', function (): void {
    $alwaysMatching = recordNote('Match');

    $revisedIntoMatch = recordNote('Other');

    recordingService()->revise($revisedIntoMatch, [
        'name' => 'Match',
    ]);

    $revisedOutOfMatch = recordNote('Match');

    recordingService()->revise($revisedOutOfMatch, [
        'name' => 'Other',
    ]);

    $matchingKeys = Recording::query()
        ->whereHasMorph('recordable', [Note::class], fn (Builder $query): Builder => $query->where('name', 'Match'))
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($matchingKeys)->toBe([$alwaysMatching->getKey(), $revisedIntoMatch->getKey()]);
});

test('a list with its content and child counts takes two queries', function (): void {
    foreach (range(1, 10) as $number) {
        $tag = recordingService()->record(new Tag([
            'name' => 'Tag '.$number,
        ]));

        recordNote('First', $tag);
        recordNote('Second', $tag);
    }

    DB::enableQueryLog();

    $tags = Recording::query()
        ->ofType(Tag::class)
        ->orderBy('position')
        ->with('recordable')
        ->withCount('children')
        ->get();

    $tags->each(fn (Recording $recording): string => $recording->recordableAs(Tag::class)->name);

    expect($tags)->toHaveCount(10)
        ->and($tags->firstOrFail()->children_count)->toBe(2)
        ->and(DB::getQueryLog())->toHaveCount(2);
});
