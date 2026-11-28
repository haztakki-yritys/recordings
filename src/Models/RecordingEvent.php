<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Models;

use Haztakki\Recordings\Concerns\BelongsToTenant;
use Haztakki\Recordings\Concerns\HasConfiguredIdentifier;
use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Recordings;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $recording_id
 * @property int|null $creator_id
 * @property RecordingAction $action
 * @property int|null $previous_recordable_id
 * @property int $recordable_id
 * @property array<string, mixed>|null $payload
 */
#[Unguarded]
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
        return [
            'recording_id' => 'integer',
            'creator_id' => 'integer',
            'action' => RecordingAction::class,
            'previous_recordable_id' => 'integer',
            'recordable_id' => 'integer',
            'payload' => 'array',
        ];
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

    protected static function booted(): void
    {
        self::creating(function (): void {
            if (! Recording::writesAllowed()) {
                throw new LogicException('History entries are only written through RecordingService.');
            }
        });

        self::updating(function (): never {
            throw new LogicException('History entries never change.');
        });

        self::deleting(function (): never {
            throw new LogicException('History entries are only removed by purging their recording.');
        });
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function chronologically(Builder $query): void
    {
        $query->orderBy($this->getQualifiedKeyName());
    }
}
