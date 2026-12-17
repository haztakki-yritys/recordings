<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests;

use Haztakki\Recordings\RecordingsServiceProvider;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use RedExplosion\Sqids\SqidsServiceProvider;

abstract class TestCase extends Orchestra
{
    use DatabaseTransactions;

    protected static ?string $schemaBuiltFor = null;

    protected function setUp(): void
    {
        parent::setUp();

        // As the guidelines have every application do.
        Model::unguard();

        NotePolicy::$restorerKeys = [];
        NotePolicy::$adminKeys = [];
    }

    protected function getPackageProviders($app): array
    {
        return [
            SqidsServiceProvider::class,
            RecordingsServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $this->configureDatabase();

        Config::set('sqids.shuffle_key', 'recordings-package-tests');
        Config::set('auth.providers.users.model', User::class);
        Config::set('app.locale', 'en_GB');
        Config::set('app.fallback_locale', 'en_GB');

        $this->configurePackage();
    }

    // SQLite runs by default. Set DB_CONNECTION to mysql or pgsql, with the
    // usual DB_* variables, to run the suite on those.
    protected function configureDatabase(): void
    {
        $connection = env('DB_CONNECTION', 'sqlite');

        Config::set('database.default', $connection);

        if ($connection === 'sqlite') {
            Config::set('database.connections.sqlite.database', $this->sqlitePath());
            Config::set('database.connections.sqlite.foreign_key_constraints', true);

            return;
        }

        Config::set("database.connections.{$connection}.host", env('DB_HOST', '127.0.0.1'));
        Config::set("database.connections.{$connection}.port", env('DB_PORT', $connection === 'pgsql' ? '5432' : '3306'));
        Config::set("database.connections.{$connection}.database", env('DB_DATABASE', 'recordings_testing'));
        Config::set("database.connections.{$connection}.username", env('DB_USERNAME', $connection === 'pgsql' ? 'postgres' : 'root'));
        Config::set("database.connections.{$connection}.password", env('DB_PASSWORD', ''));
    }

    protected function sqlitePath(): string
    {
        $path = env('DB_DATABASE', __DIR__.'/database.sqlite');

        if ($path === ':memory:') {
            return $path;
        }

        if (! file_exists($path)) {
            touch($path);
        }

        return $path;
    }

    protected function configurePackage(): void {}

    protected function schemaMode(): string
    {
        return 'single';
    }

    protected function defineDatabaseMigrations(): void
    {
        // The tenancy modes need different tables, so the schema is built once
        // for each mode and every test runs in a transaction on top of it. An
        // in-memory database starts empty for every test, so it is rebuilt.
        if (static::$schemaBuiltFor === $this->schemaMode() && ! $this->usesInMemoryDatabase()) {
            return;
        }

        $this->buildSchema();

        static::$schemaBuiltFor = $this->schemaMode();
    }

    protected function usesInMemoryDatabase(): bool
    {
        return env('DB_CONNECTION', 'sqlite') === 'sqlite' && env('DB_DATABASE') === ':memory:';
    }

    protected function buildSchema(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::dropAllTables();
        Schema::enableForeignKeyConstraints();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();

            $table->string('name');
        });

        Schema::create('teams', function (Blueprint $table): void {
            $table->id();

            $table->string('name');
        });

        (require __DIR__.'/../database/migrations/create_recordings_table.php')->up();
        (require __DIR__.'/../database/migrations/create_recording_events_table.php')->up();

        foreach (glob(__DIR__.'/Fixtures/schema/*.php') ?: [] as $fixtureSchema) {
            (require $fixtureSchema)();
        }
    }
}
