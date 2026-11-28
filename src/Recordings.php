<?php

declare(strict_types=1);

namespace Haztakki\Recordings;

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use LogicException;

class Recordings
{
    /**
     * @return class-string<Recording>
     */
    public static function recordingModel(): string
    {
        return static::modelFor('recording', Recording::class);
    }

    /**
     * @return class-string<RecordingEvent>
     */
    public static function recordingEventModel(): string
    {
        return static::modelFor('recording_event', RecordingEvent::class);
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
        return static::tableFor('recordings');
    }

    public static function recordingEventsTable(): string
    {
        return static::tableFor('recording_events');
    }

    public static function recordingsColumn(string $column): string
    {
        return static::recordingsTable().'.'.$column;
    }

    public static function recordingEventsColumn(string $column): string
    {
        return static::recordingEventsTable().'.'.$column;
    }

    /**
     * @return 'id'|'uuid'|'sqid'
     */
    public static function identifier(): string
    {
        $identifier = Config::get('haztakki-recordings.identifier') ?? 'id';

        return match ($identifier) {
            'id', 'uuid', 'sqid' => $identifier,
            default => throw new LogicException('haztakki-recordings.identifier must be id, uuid or sqid.'),
        };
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

    protected static function tableFor(string $key): string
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
    protected static function modelFor(string $key, string $default): string
    {
        $model = Config::get("haztakki-recordings.models.{$key}") ?? $default;

        if (! is_string($model) || ! is_a($model, $default, true)) {
            throw new LogicException(sprintf('haztakki-recordings.models.%s must be [%s] or a class that extends it.', $key, $default));
        }

        return $model;
    }
}
