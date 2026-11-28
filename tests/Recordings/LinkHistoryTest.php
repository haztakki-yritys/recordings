<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Links\RecordingLink;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Services\RecordingLinkService;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Illuminate\Support\Facades\App;

beforeEach(function (): void {
    $this->user = signIn();

    $this->links = App::make(RecordingLinkService::class);

    $this->links->define('note.tags', new RecordingLink(
        from: Note::class,
        to: Tag::class,
        table: 'note_tag',
        fromColumn: 'note_id',
        toColumn: 'tag_id',
        where: ['role' => 'label'],
    ));
});

function recordTagForLinkHistory(string $name): Recording
{
    return recordingService()->record(new Tag([
        'name' => $name,
    ]));
}

/**
 * @return list<array<string, mixed>>
 */
function linkChangesOf(Recording $recording): array
{
    return $recording->events()
        ->where('action', RecordingAction::LinksChanged)
        ->chronologically()
        ->get()
        ->map(fn (RecordingEvent $event): array => [
            'creator_id' => $event->creator_id,
            ...$event->payload,
        ])
        ->all();
}

test('linking and unlinking are each written to history with who made the change', function (): void {
    $note = recordNote();
    $urgent = recordTagForLinkHistory('Urgent');
    $later = recordTagForLinkHistory('Later');

    $this->links->sync('note.tags', $note, [$later->getKey(), $urgent->getKey()]);
    $this->links->sync('note.tags', $note, [$later->getKey()]);

    $added = [$urgent->getKey(), $later->getKey()];

    sort($added);

    expect(linkChangesOf($note))->toEqual([
        [
            'creator_id' => $this->user->getKey(),
            'link' => 'note.tags',
            'added' => $added,
            'removed' => [],
        ],
        [
            'creator_id' => $this->user->getKey(),
            'link' => 'note.tags',
            'added' => [],
            'removed' => [$urgent->getKey()],
        ],
    ]);
});

test('history finds the recordings that were unlinked from another', function (): void {
    $tag = recordTagForLinkHistory('Urgent');
    $kept = recordNote('Kept');
    $unlinked = recordNote('Unlinked');

    $this->links->sync('note.tags', $kept, [$tag->getKey()]);
    $this->links->sync('note.tags', $unlinked, [$tag->getKey()]);
    $this->links->sync('note.tags', $unlinked, []);

    $unlinkedFromTag = RecordingEvent::query()
        ->where('action', RecordingAction::LinksChanged)
        ->where('payload->link', 'note.tags')
        ->whereJsonContains('payload->removed', $tag->getKey())
        ->pluck('recording_id')
        ->all();

    expect($unlinkedFromTag)->toBe([$unlinked->getKey()]);
});
