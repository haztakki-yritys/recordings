<?php

declare(strict_types=1);

namespace Haztakki\Recordings;

use Haztakki\Recordings\Console\PurgeDiscardedRecordings;
use Haztakki\Recordings\Contracts\DecidesRecycleBinRetention;
use Haztakki\Recordings\Contracts\DecidesRecycleBinVisibility;
use Haztakki\Recordings\Services\RecordingLinkService;
use Haztakki\Recordings\Services\RecycleBinService;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class RecordingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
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

        $this->publishesMigrations([
            $this->packagePath('database/migrations') => $this->app->databasePath('migrations'),
        ], 'haztakki-recordings-migrations');

        $this->publishes([
            $this->packagePath('lang') => $this->app->langPath('vendor/haztakki-recordings'),
        ], 'haztakki-recordings-translations');
    }

    protected function configuredClass(string $key): string
    {
        return (string) Config::get("haztakki-recordings.{$key}");
    }

    protected function packagePath(string $path): string
    {
        return dirname(__DIR__).'/'.$path;
    }
}
