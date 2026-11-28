<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\RecordingEvent;

beforeEach(function (): void {
    signIn();
});

test('nested event details add to the outer ones and each set ends with its callback', function (): void {
    $recording = recordNote();

    recordingService()->withEventDetails([
        'source' => 'import',
    ], function () use ($recording): void {
        recordingService()->withEventDetails([
            'batch' => 'nightly',
        ], function () use ($recording): void {
            recordingService()->revise($recording, [
                'name' => 'Imported plan',
            ]);
        });

        recordingService()->archive($recording);
    });

    recordingService()->restore($recording);

    $payloads = $recording->events()
        ->chronologically()
        ->get()
        ->map(fn (RecordingEvent $event): ?array => $event->payload)
        ->all();

    expect($payloads[0])->toBeNull()
        ->and($payloads[1])->toMatchArray([
            'source' => 'import',
            'batch' => 'nightly',
        ])
        ->and($payloads[2])->toMatchArray([
            'source' => 'import',
        ])
        ->and($payloads[2])->not->toHaveKey('batch')
        ->and($payloads[3])->not->toHaveKey('source');
});
