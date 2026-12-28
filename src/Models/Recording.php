<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Models;

use Carbon\CarbonImmutable;
use Closure;
use Haztakki\Recordings\Concerns\BelongsToTenant;
use Haztakki\Recordings\Concerns\HasConfiguredIdentifier;
use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Scopes\ActiveRecordingScope;
use Haztakki\Recordings\Models\Scopes\TenantScope;
use Haztakki\Recordings\Recordings;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * @property int|string|null $parent_id
 * @property int|string|null $root_id
 * @property string $recordable_type
 * @property int|string $recordable_id
 * @property RecordingStatus $status
 * @property int|string|null $archived_root_id
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $discarded_at
 * @property int $position
 * @property int|string|null $creator_id
 */
#[ScopedBy(ActiveRecordingScope::class)]
class Recording extends Model
{
    use BelongsToTenant;
    use HasConfiguredIdentifier;

    protected static bool $writesAllowed = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        $keyType = $this->getKeyType();

        return [
            'parent_id' => $keyType,
            'root_id' => $keyType,
            'recordable_id' => $keyType,
            'status' => RecordingStatus::class,
            'archived_root_id' => $keyType,
            'archived_at' => 'immutable_datetime',
            'discarded_at' => 'immutable_datetime',
            'position' => 'integer',
            'creator_id' => Recordings::keyTypeOf(Recordings::userModel()),
        ];
    }

    protected static function booted(): void
    {
        self::creating(function (): void {
            self::ensureCreatingThroughService();
        });

        self::updating(function (Recording $recording): void {
            $recording->ensureChangingThroughService();
        });

        self::deleting(function (): never {
            throw new LogicException('Recordings are only removed by purging.');
        });
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function allowWrites(Closure $callback): mixed
    {
        $previouslyAllowed = self::$writesAllowed;

        self::$writesAllowed = true;

        try {
            return $callback();
        } finally {
            self::$writesAllowed = $previouslyAllowed;
        }
    }

    public static function writesAllowed(): bool
    {
        return self::$writesAllowed;
    }

    public function getTable(): string
    {
        return Recordings::recordingsTable();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function recordable(): MorphTo
    {
        return $this->morphTo()
            ->withoutGlobalScope(TenantScope::class);
    }

    /**
     * @return BelongsTo<static, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(static::class, 'parent_id')
            ->withInactive()
            ->withoutTenant();
    }

    /**
     * @return HasMany<static, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(static::class, 'parent_id')
            ->withoutTenant();
    }

    /**
     * @return BelongsTo<static, $this>
     */
    public function root(): BelongsTo
    {
        return $this->belongsTo(static::class, 'root_id')
            ->withInactive()
            ->withoutTenant();
    }

    /**
     * @return HasMany<static, $this>
     */
    public function archivedGroup(): HasMany
    {
        return $this->hasMany(static::class, 'archived_root_id')
            ->withInactive()
            ->withoutTenant();
    }

    /**
     * @return HasMany<RecordingEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Recordings::recordingEventModel(), 'recording_id')
            ->withoutTenant();
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Recordings::userModel(), 'creator_id');
    }

    public function hasStatus(RecordingStatus $status): bool
    {
        return $this->status === $status;
    }

    public function isActive(): bool
    {
        return $this->status === RecordingStatus::Active;
    }

    public function isArchived(): bool
    {
        return $this->status === RecordingStatus::Archived;
    }

    public function isDiscarded(): bool
    {
        return $this->status === RecordingStatus::Discarded;
    }

    /**
     * @phpstan-assert-if-true int|string $this->parent_id
     */
    public function hasParent(): bool
    {
        return $this->parent_id !== null;
    }

    public function isChildOf(Recording $parent): bool
    {
        return $this->parent_id === $parent->getKey();
    }

    public function isSiblingOf(Recording $recording): bool
    {
        return $this->parent_id === $recording->parent_id
            && $this->recordable_type === $recording->recordable_type;
    }

    public function isRootedAt(int|string|null $rootId): bool
    {
        return $this->root_id === $rootId;
    }

    public function isAtPosition(int $position): bool
    {
        return $this->position === $position;
    }

    public function isAtVersionOf(RecordingEvent $event): bool
    {
        return $this->recordable_id === $event->recordable_id;
    }

    public function isChildOfRoot(): bool
    {
        return $this->parent_id === $this->root_id;
    }

    public function isArchivedOnItsOwn(): bool
    {
        return $this->archived_root_id === $this->getKey();
    }

    public function hasArchivedAt(): bool
    {
        return $this->archived_at !== null;
    }

    public function wasArchivedBy(Model $user): bool
    {
        return $this->archiverKey() === $user->getKey();
    }

    public function archiverKey(): int|string|null
    {
        $archiverKey = array_key_exists('archived_by_id', $this->getAttributes())
            ? $this->getAttribute('archived_by_id')
            : $this->latestArchiverKey();

        return Recordings::keyOf(Recordings::userModel(), $archiverKey);
    }

    public function isInSameTreeAs(Recording $recording): bool
    {
        return $this->rootKey() === $recording->rootKey();
    }

    /**
     * @param  class-string<Model>  $type
     */
    public function isA(string $type): bool
    {
        return $this->recordable_type === (new $type)->getMorphClass();
    }

    public function rootKey(): int|string
    {
        return $this->root_id ?? $this->getKey();
    }

    /**
     * @template TRecordable of Model
     *
     * @param  class-string<TRecordable>  $type
     * @return TRecordable
     */
    public function recordableAs(string $type): Model
    {
        $recordable = $this->recordable;

        if ($recordable === null) {
            throw new LogicException(sprintf('Recording [%s] has lost its content because no [%s] row [%s] exists.', $this->identifier(), $this->recordable_type, $this->recordable_id));
        }

        if (! $recordable instanceof $type) {
            throw new LogicException(sprintf('Recording [%s] holds a [%s], not a [%s].', $this->identifier(), $this->recordable_type, $type));
        }

        return $recordable;
    }

    /**
     * @param  Builder<static>  $query
     * @param  class-string<Model>  $type
     */
    #[Scope]
    protected function ofType(Builder $query, string $type): void
    {
        $query->where($this->qualifyColumn('recordable_type'), (new $type)->getMorphClass());
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function inTree(Builder $query, Recording $root): void
    {
        $query->where($this->qualifyColumn('root_id'), $root->getKey());
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withInactive(Builder $query): void
    {
        $query->withoutGlobalScope(ActiveRecordingScope::class);
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function onlyArchived(Builder $query): void
    {
        $query->withInactive()
            ->where($this->qualifyColumn('status'), RecordingStatus::Archived);
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function onlyDiscarded(Builder $query): void
    {
        $query->withInactive()
            ->where($this->qualifyColumn('status'), RecordingStatus::Discarded);
    }

    private static function ensureCreatingThroughService(): void
    {
        if (! self::writesAllowed()) {
            throw new LogicException('Recordings are only created through RecordingService.');
        }
    }

    private function ensureChangingThroughService(): void
    {
        if (! self::writesAllowed() && $this->guardedChanges() !== []) {
            throw new LogicException('A recording only changes through RecordingService, apart from its position.');
        }
    }

    private function latestArchiverKey(): mixed
    {
        return $this->events()
            ->withoutTenant()
            ->where('action', RecordingAction::Archived)
            ->latest('id')
            ->value('creator_id');
    }

    /**
     * @return list<string>
     */
    private function guardedChanges(): array
    {
        return array_values(array_diff(array_keys($this->getDirty()), [
            'position',
            $this->getUpdatedAtColumn(),
        ]));
    }
}
