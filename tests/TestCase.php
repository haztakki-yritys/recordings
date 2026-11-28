<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests;

use Haztakki\Recordings\RecordingsServiceProvider;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use RedExplosion\Sqids\SqidsServiceProvider;

/**
 * Builds the schema once for each tenancy mode and runs every test in a
 * transaction, because the two modes need different tables.
 */
abstract class TestCase extends Orchestra
{
    use DatabaseTransactions;

    protected static ?string $schemaBuiltFor = null;

    protected function setUp(): void
    {
        parent::setUp();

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
        $this->configureDatabase($app);

        $app['config']->set('sqids.shuffle_key', 'recordings-package-tests');
        $app['config']->set('auth.providers.users.model', User::class);

        $this->configureTenancy($app);
    }

    /**
     * SQLite runs by default. Set DB_CONNECTION to mysql or pgsql, with the
     * usual DB_* variables, to run the suite on those.
     */
    protected function configureDatabase($app): void
    {
        $connection = env('DB_CONNECTION', 'sqlite');

        $app['config']->set('database.default', $connection);

        if ($connection === 'sqlite') {
            $app['config']->set('database.connections.sqlite.database', $this->sqlitePath());
            $app['config']->set('database.connections.sqlite.foreign_key_constraints', true);

            return;
        }

        $app['config']->set("database.connections.{$connection}.host", env('DB_HOST', '127.0.0.1'));
        $app['config']->set("database.connections.{$connection}.port", env('DB_PORT', $connection === 'pgsql' ? '5432' : '3306'));
        $app['config']->set("database.connections.{$connection}.database", env('DB_DATABASE', 'recordings_testing'));
        $app['config']->set("database.connections.{$connection}.username", env('DB_USERNAME', $connection === 'pgsql' ? 'postgres' : 'root'));
        $app['config']->set("database.connections.{$connection}.password", env('DB_PASSWORD', ''));
    }

    protected function sqlitePath(): string
    {
        $path = env('DB_DATABASE', __DIR__.'/database.sqlite');

        if (! file_exists($path)) {
            touch($path);
        }

        return $path;
    }

    protected function configureTenancy($app): void {}

    protected function schemaMode(): string
    {
        return 'single';
    }

    protected function defineDatabaseMigrations(): void
    {
        if (static::$schemaBuiltFor === $this->schemaMode()) {
            return;
        }

        $this->buildSchema();

        static::$schemaBuiltFor = $this->schemaMode();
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
