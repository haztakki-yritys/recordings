<?php

declare(strict_types=1);

namespace Haztakki\Recordings;

use Haztakki\Recordings\Contracts\Identifier;
use Haztakki\Recordings\Identifiers\UlidIdentifier;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use LogicException;

class Recordings
{
    /**
     * @var array<class-string<Model>, string>
     */
    private static array $keyTypes = [];

    /**
     * @return class-string<Recording>
     */
    public static function recordingModel(): string
    {
        return self::modelFor('recording', Recording::class);
    }

    /**
     * @return class-string<RecordingEvent>
     */
    public static function recordingEventModel(): string
    {
        return self::modelFor('recording_event', RecordingEvent::class);
    }

    /**
     * @return class-string<Model>
     */
    public static function userModel(): string
    {
        $model = Config::get('haztakki-recordings.models.user') ?? Config::get('auth.providers.users.model');

        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            throw new LogicException('Set haztakki-recordings.models.user to the model that records changes.');
        }

        return $model;
    }

    /**
     * @return Builder<Recording>
     */
    public static function recordings(): Builder
    {
        return static::recordingModel()::query();
    }

    /**
     * @return Builder<RecordingEvent>
     */
    public static function recordingEvents(): Builder
    {
        return static::recordingEventModel()::query();
    }

    public static function recordingsTable(): string
    {
        return self::tableFor('recordings');
    }

    public static function recordingEventsTable(): string
    {
        return self::tableFor('recording_events');
    }

    public static function recordingsColumn(string $column): string
    {
        return static::recordingsTable().'.'.$column;
    }

    public static function recordingEventsColumn(string $column): string
    {
        return static::recordingEventsTable().'.'.$column;
    }

    public static function identifier(): Identifier
    {
        $class = Config::get('haztakki-recordings.identifier') ?? UlidIdentifier::class;

        if (! is_string($class) || ! is_a($class, Identifier::class, true)) {
            throw new LogicException(sprintf('haztakki-recordings.identifier must be a class that implements [%s], such as [%s].', Identifier::class, UlidIdentifier::class));
        }

        if (! App::bound($class)) {
            App::scoped($class);
        }

        return App::make($class);
    }

    public static function hasIntegerKeys(): bool
    {
        return self::isInteger(self::keyTypeOf(self::recordingModel()));
    }

    // Some database drivers return numbers as strings, so every
    // key read without a model passes through here.
    public static function key(mixed $key): int|string
    {
        return self::nullableKey($key) ?? throw new LogicException('A recording key is missing.');
    }

    public static function nullableKey(mixed $key): int|string|null
    {
        return self::keyOf(self::recordingModel(), $key);
    }

    /**
     * @param  class-string<Model>  $model
     */
    public static function keyOf(string $model, mixed $key): int|string|null
    {
        return self::castKey($key, self::keyTypeOf($model));
    }

    // Remembered, as making a model for every key takes far longer than reading the key.
    /**
     * @param  class-string<Model>  $model
     */
    public static function keyTypeOf(string $model): string
    {
        return self::$keyTypes[$model] ??= (new $model)->getKeyType();
    }

    /**
     * @internal
     */
    public static function forgetKeyTypes(): void
    {
        self::$keyTypes = [];
    }

    public static function requiresCreator(): bool
    {
        return (bool) Config::get('haztakki-recordings.require_creator', true);
    }

    /**
     * @return positive-int
     */
    public static function transactionAttempts(): int
    {
        $attempts = Config::get('haztakki-recordings.transaction_attempts');

        return is_numeric($attempts) ? max(1, (int) $attempts) : 3;
    }

    private static function isInteger(string $keyType): bool
    {
        return in_array($keyType, ['int', 'integer'], true);
    }

    private static function castKey(mixed $key, string $keyType): int|string|null
    {
        if (self::isInteger($keyType)) {
            return is_numeric($key) ? (int) $key : null;
        }

        return is_int($key) || (is_string($key) && $key !== '') ? (string) $key : null;
    }

    private static function tableFor(string $key): string
    {
        $table = Config::get("haztakki-recordings.tables.{$key}");

        return is_string($table) && $table !== '' ? $table : $key;
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $default
     * @return class-string<TModel>
     */
    private static function modelFor(string $key, string $default): string
    {
        $model = Config::get("haztakki-recordings.models.{$key}") ?? $default;

        if (! is_string($model) || ! is_a($model, $default, true)) {
            throw new LogicException(sprintf('haztakki-recordings.models.%s must be [%s] or a class that extends it.', $key, $default));
        }

        return $model;
    }
}
