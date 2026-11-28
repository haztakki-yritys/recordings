<?php

declare(strict_types=1);

use Haztakki\Recordings\Links\RecordingLink;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Rules\RecordingRules;
use Haztakki\Recordings\Services\RecordingLinkService;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\Tag;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

beforeEach(function (): void {
    $this->user = signIn();
});

test('recordings and their history live in the configured tables', function (): void {
    $recording = recordNote();

    expect(Schema::hasTable('recordings'))->toBeFalse()
        ->and(DB::table('content_recordings')->count())->toBe(1)
        ->and(DB::table('content_recording_events')->where('recording_id', $recording->getKey())->count())->toBe(1);
});

test('the Recycle Bin, purge, links and rules work with the configured tables', function (): void {
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', 0);

    NotePolicy::$restorerKeys = [$this->user->getKey()];

    $recycleBin = App::make(RecycleBinService::class);
    $recycleBin->register(Note::class, 'Note');

    $links = App::make(RecordingLinkService::class);
    $links->define('note.tags', new RecordingLink(Note::class, Tag::class, 'note_tag', 'note_id', 'tag_id'));

    $note = recordNote();
    $tag = recordingService()->record(new Tag(['name' => 'Urgent']));

    $links->sync('note.tags', $note, [$tag->getKey()]);

    $rulePasses = Validator::make(['note' => $note->getKey()], ['note' => [RecordingRules::exists(Note::class)]])->passes();

    $linkedCount = $links->withCount('note.tags', Recording::query()->ofType(Note::class), 'tags_count')->value('tags_count');

    recordingService()->archive($note);

    $listed = $recycleBin->archivedRootsVisibleTo($this->user)->pluck('content_recordings.id')->all();

    $recycleBin->deleteForever($this->user, [freshRecording($note)->identifier()]);

    expect($rulePasses)->toBeTrue()
        ->and((int) $linkedCount)->toBe(1)
        ->and($listed)->toBe([$note->getKey()])
        ->and(Recording::query()->withInactive()->whereKey($note->getKey())->exists())->toBeFalse();
});
