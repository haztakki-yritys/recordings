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
    return $query
        ->with('recordable')
        ->orderBy('id')
        ->get()
        ->map(fn (Recording $recording): string => $recording->recordableAs(Note::class)->name)
        ->values()
        ->all();
}

it('hides archived and discarded recordings unless asked for', function (): void {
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

it('returns only recordings of the type a query asks for', function (): void {
    recordNote('First');

    recordingService()->record(new Tag([
        'name' => 'A different type',
    ]));

    recordNote('Second');

    expect(noteNamesFrom(Recording::query()
        ->ofType(Note::class)))->toBe(['First', 'Second']);
});

it('filters content through the current version only', function (): void {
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

it('loads a list with its content and child counts in two queries', function (): void {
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
