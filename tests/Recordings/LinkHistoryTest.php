<?php

declare(strict_types=1);

use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Recordings;

beforeEach(function (): void {
    $this->user = signIn();

    defineNoteTagsLink();
});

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

it('writes linking and unlinking to history with who made each change', function (): void {
    $note = recordNote();
    $urgent = recordTag('Urgent');
    $later = recordTag('Later');

    linkService()->sync('note.tags', $note, [$later->getKey(), $urgent->getKey()]);
    linkService()->sync('note.tags', $note, [$later->getKey()]);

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

it('finds the recordings that were unlinked from another in history', function (): void {
    $tag = recordTag('Urgent');
    $kept = recordNote('Kept');
    $unlinked = recordNote('Unlinked');

    linkService()->sync('note.tags', $kept, [$tag->getKey()]);
    linkService()->sync('note.tags', $unlinked, [$tag->getKey()]);
    linkService()->sync('note.tags', $unlinked, []);

    $unlinkedFromTag = Recordings::recordingEvents()
        ->where('action', RecordingAction::LinksChanged)
        ->where('payload->link', 'note.tags')
        ->whereJsonContains('payload->removed', $tag->getKey())
        ->pluck('recording_id')
        ->all();

    expect($unlinkedFromTag)->toBe([$unlinked->getKey()]);
});
