<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Rules\RecordingRules;
use Haztakki\Recordings\Tests\Fixtures\Note;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

beforeEach(function (): void {
    $this->user = signIn();
});

it('keeps recordings and their history in the configured tables', function (): void {
    $recording = recordNote();

    $historyCount = DB::table('content_recording_events')
        ->where('recording_id', $recording->getKey())
        ->count();

    expect(Schema::hasTable('recordings'))->toBeFalse()
        ->and(DB::table('content_recordings')->count())->toBe(1)
        ->and($historyCount)->toBe(1);
});

it('runs the Recycle Bin, purge, links, and rules on the configured tables', function (): void {
    Config::set('haztakki-recordings.recycle_bin.discarded_retention_in_days', 0);

    $recycleBin = registerNotesInRecycleBin($this->user);

    defineNoteTagsLink();

    $note = recordNote();
    $tag = recordTag('Urgent');

    linkService()->sync('note.tags', $note, [$tag->getKey()]);

    $rulePasses = Validator::make(['note' => $note->identifier()], ['note' => [RecordingRules::exists(Note::class)]])->passes();

    $linkedCount = linkService()
        ->withCount('note.tags', Recording::query()->ofType(Note::class), 'tags_count')
        ->value('tags_count');

    recordingService()->archive($note);

    $listed = $recycleBin
        ->archivedRootsVisibleTo($this->user)
        ->pluck('content_recordings.id')
        ->all();

    $recycleBin->deleteForever(allowedInRecycleBin($this->user, [freshRecording($note)->identifier()], 'forceDelete'));

    expect($rulePasses)->toBeTrue()
        ->and((int) $linkedCount)->toBe(1)
        ->and($listed)->toBe([$note->getKey()])
        ->and(recordingExists($note))->toBeFalse();
});

it('adds the column the configured identifier stores in the migrations', function (): void {
    expect(Schema::hasColumn('content_recordings', 'ulid'))->toBeTrue()
        ->and(Schema::hasColumn('content_recording_events', 'ulid'))->toBeTrue()
        ->and(freshRecording(recordNote())->identifier())->toBeString()->toHaveLength(26);
});
