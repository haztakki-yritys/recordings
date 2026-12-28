<?php

declare(strict_types=1);

use Haztakki\Recordings\RecordingsServiceProvider;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

it('publishes only the migrations the application doesn\'t have, whatever their dates', function (): void {
    // A folder of its own, as tests running at the same time share the application's.
    $directory = sys_get_temp_dir().'/publishing-'.Str::random();

    File::makeDirectory("{$directory}/migrations", recursive: true);

    App::useDatabasePath($directory);

    $published = fn (): array => File::glob("{$directory}/migrations/*.php");

    $publish = function () use ($published): array {
        // What earlier boots offered is kept for the whole process, which only a test boots twice in.
        ServiceProvider::$publishes = [];
        ServiceProvider::$publishGroups = [];

        App::register(RecordingsServiceProvider::class, force: true);

        Artisan::call('vendor:publish', ['--tag' => 'haztakki-recordings-migrations']);

        return $published();
    };

    $names = fn (array $paths): array => array_map(fn (string $path): string => (string) preg_replace('/^[\d_]+/', '', basename($path)), $paths);

    try {
        $first = $publish();
        $second = $publish();

        File::delete($first[0]);

        $third = $publish();
    } finally {
        File::deleteDirectory($directory);
    }

    expect($names($first))
        ->toBe($names(File::glob(dirname(__DIR__, 2).'/database/migrations/*.php')))
        ->and($second)->toBe($first)
        ->and($names($third))->toEqualCanonicalizing($names($first));
});
