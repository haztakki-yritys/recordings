<?php

declare(strict_types=1);

namespace Haztakki\Recordings;

use Haztakki\Recordings\Console\PurgeDiscardedRecordings;
use Haztakki\Recordings\Contracts\DecidesRecycleBinRetention;
use Haztakki\Recordings\Contracts\DecidesRecycleBinVisibility;
use Haztakki\Recordings\Services\RecordingLinkService;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class RecordingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Recordings::forgetKeyTypes();

        $this->mergeConfigFrom($this->packagePath('config/haztakki-recordings.php'), 'haztakki-recordings');

        $this->app->singleton(Tenancy::class);
        $this->app->singleton(RecycleBinService::class);
        $this->app->singleton(RecordingLinkService::class);

        $this->app->bind(DecidesRecycleBinVisibility::class, fn () => $this->app->make($this->configuredClass('recycle_bin.visibility')));
        $this->app->bind(DecidesRecycleBinRetention::class, fn () => $this->app->make($this->configuredClass('recycle_bin.retention')));
    }

    public function boot(): void
    {
        Gate::policy(Recordings::recordingModel(), $this->configuredClass('policy'));

        $this->loadTranslationsFrom($this->packagePath('lang'), 'haztakki-recordings');

        if ($this->app->runningInConsole()) {
            $this->commands([
                PurgeDiscardedRecordings::class,
            ]);

            $this->offerPublishing();
        }
    }

    protected function offerPublishing(): void
    {
        $this->publishes([
            $this->packagePath('config/haztakki-recordings.php') => $this->app->configPath('haztakki-recordings.php'),
        ], 'haztakki-recordings-config');

        $this->publishesMigrations($this->unpublishedMigrations(), 'haztakki-recordings-migrations');

        $this->publishes([
            $this->packagePath('lang') => $this->app->langPath('vendor/haztakki-recordings'),
        ], 'haztakki-recordings-translations');
    }

    // Laravel gives each published migration a new date, so publishing again would copy those the
    // application already has a second time. Only the ones it doesn't have are offered.
    /**
     * @return array<string, string>
     */
    protected function unpublishedMigrations(): array
    {
        $directory = $this->app->databasePath('migrations');

        $published = array_map($this->migrationName(...), File::glob($directory.'/*.php'));

        return Collection::make(File::glob($this->packagePath('database/migrations/*.php')))
            ->reject(fn (string $path): bool => in_array($this->migrationName($path), $published, true))
            ->mapWithKeys(fn (string $path): array => [$path => $directory.'/'.basename($path)])
            ->all();
    }

    protected function migrationName(string $path): string
    {
        return (string) preg_replace('/^[\d_]+/', '', basename($path));
    }

    private function configuredClass(string $key): string
    {
        return (string) Config::get("haztakki-recordings.{$key}");
    }

    private function packagePath(string $path): string
    {
        return dirname(__DIR__).'/'.$path;
    }
}
