<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests;

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\RecordingsServiceProvider;
use Haztakki\Recordings\Tests\Fixtures\NotePolicy;
use Haztakki\Recordings\Tests\Fixtures\TestKeys;
use Haztakki\Recordings\Tests\Fixtures\Ulid;
use Haztakki\Recordings\Tests\Fixtures\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\App;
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

        $this->configureKeyType();
        $this->configurePackage();
    }

    // Keys are integers by default. Set KEY_TYPE to ulid to run the suite with ULIDs.
    protected function configureKeyType(): void
    {
        $this->useKeys(ulids: env('KEY_TYPE') === 'ulid');
    }

    protected function useKeys(bool $ulids): void
    {
        TestKeys::$areUlids = $ulids;

        Recordings::forgetKeyTypes();

        if ($ulids) {
            Config::set('haztakki-recordings.models.recording', Ulid\Recording::class);
            Config::set('haztakki-recordings.models.recording_event', Ulid\RecordingEvent::class);

            // The tests' routes name the package's models, where an application would name its own.
            App::bind(Recording::class, Ulid\Recording::class);
            App::bind(RecordingEvent::class, Ulid\RecordingEvent::class);
        }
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
        if (static::$schemaBuiltFor === $this->schemaKey() && ! $this->usesInMemoryDatabase()) {
            return;
        }

        $this->buildSchema();

        static::$schemaBuiltFor = $this->schemaKey();
    }

    protected function schemaKey(): string
    {
        return $this->schemaMode().':'.(TestKeys::$areUlids ? 'ulid' : 'integer');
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
            TestKeys::definePrimaryKey($table);

            $table->string('name');
        });

        Schema::create('teams', function (Blueprint $table): void {
            TestKeys::definePrimaryKey($table);

            $table->string('name');
        });

        $this->migrate('2026_12_08_000001_create_recordings_table.php');
        $this->migrate('2026_12_08_000002_create_recording_events_table.php');

        foreach (glob(__DIR__.'/Fixtures/schema/*.php') ?: [] as $fixtureSchema) {
            (require $fixtureSchema)();
        }
    }

    // With ULIDs, the migrations are changed the way the README tells an application to change them.
    protected function migrate(string $file): void
    {
        $path = dirname(__DIR__).'/database/migrations/'.$file;

        if (! TestKeys::$areUlids) {
            (require $path)->up();

            return;
        }

        $filesystem = new Filesystem;
        $changedPath = (string) tempnam(sys_get_temp_dir(), 'recordings-ulid-');

        $filesystem->put($changedPath, strtr($filesystem->get($path), [
            '$table->id();' => "\$table->ulid('id');\n\$table->primary('id');",
            '$table->foreignId(' => '$table->foreignUlid(',
            '$table->unsignedBigInteger(' => '$table->ulid(',
        ]));

        try {
            (require $changedPath)->up();
        } finally {
            $filesystem->delete($changedPath);
        }
    }
}
