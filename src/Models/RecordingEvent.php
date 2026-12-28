<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Models;

use Haztakki\Recordings\Concerns\BelongsToTenant;
use Haztakki\Recordings\Concerns\HasConfiguredIdentifier;
use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Recordings;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int|string $recording_id
 * @property int|string|null $creator_id
 * @property RecordingAction $action
 * @property int|string|null $previous_recordable_id
 * @property int|string $recordable_id
 * @property array<string, mixed>|null $payload
 */
class RecordingEvent extends Model
{
    use BelongsToTenant;
    use HasConfiguredIdentifier;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        $keyType = Recordings::keyTypeOf(Recordings::recordingModel());

        return [
            'recording_id' => $keyType,
            'creator_id' => Recordings::keyTypeOf(Recordings::userModel()),
            'action' => RecordingAction::class,
            'previous_recordable_id' => $keyType,
            'recordable_id' => $keyType,
            'payload' => 'array',
        ];
    }

    protected static function booted(): void
    {
        self::creating(function (): void {
            self::ensureWritingThroughService();
        });

        self::updating(function (): never {
            throw new LogicException('History entries never change.');
        });

        self::deleting(function (): never {
            throw new LogicException('History entries are only removed by purging their recording.');
        });
    }

    public function getTable(): string
    {
        return Recordings::recordingEventsTable();
    }

    /**
     * @return BelongsTo<Recording, $this>
     */
    public function recording(): BelongsTo
    {
        return $this->belongsTo(Recordings::recordingModel(), 'recording_id')
            ->withInactive()
            ->withoutTenant();
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Recordings::userModel(), 'creator_id');
    }

    public function isVersion(): bool
    {
        return $this->action->isVersion();
    }

    public function isFor(Recording $recording): bool
    {
        return $this->recording_id === $recording->getKey();
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function chronologically(Builder $query): void
    {
        $query->orderBy($this->getQualifiedKeyName());
    }

    private static function ensureWritingThroughService(): void
    {
        if (! Recording::writesAllowed()) {
            throw new LogicException('History entries are only written through RecordingService.');
        }
    }
}
