<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Services;

use Closure;
use Haztakki\Recordings\Contracts\Versioned;
use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use LogicException;
use Throwable;

class RecordingService
{
    public function __construct(protected Tenancy $tenancy) {}

    /**
     * @template TResult
     *
     * @param  (Closure(): TResult)|null  $callback
     * @return ($callback is null ? null : TResult)
     */
    public function recordAs(Model $creator, ?Closure $callback = null): mixed
    {
        $previousCreatorId = Context::get($this->creatorContextKey());

        Context::add($this->creatorContextKey(), $creator->getKey());

        // Without a callback, the creator holds for the rest of the request or job.
        if ($callback === null) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $this->restoreCreator($previousCreatorId);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function recordAsSystem(Closure $callback): mixed
    {
        $previousCreatorId = Context::get($this->creatorContextKey());
        $previouslySystem = Context::getHidden($this->systemContextKey());

        Context::forget($this->creatorContextKey());
        Context::addHidden($this->systemContextKey(), true);

        try {
            return $callback();
        } finally {
            $this->restoreSystem($previouslySystem);
            $this->restoreCreator($previousCreatorId);
        }
    }

    /**
     * @template TResult
     *
     * @param  array<string, mixed>  $details
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function withEventDetails(array $details, Closure $callback): mixed
    {
        $previousDetails = Context::getHidden($this->eventDetailsContextKey());

        Context::addHidden($this->eventDetailsContextKey(), [...$this->eventDetails(), ...$details]);

        try {
            return $callback();
        } finally {
            $this->restoreEventDetails($previousDetails);
        }
    }

    public function record(Model&Versioned $content, ?Recording $parent = null): Recording
    {
        $this->ensureNew($content);
        $this->ensureParentSaved($parent);

        $creatorId = $this->creatorId();
        $tenantKey = $this->tenancy->requireCurrentKey(new (Recordings::recordingModel()));
        $unsavedAttributes = $content->getAttributes();
        $committed = false;

        try {
            return DB::transaction(function () use ($content, $parent, $creatorId, $tenantKey, $unsavedAttributes, &$committed): Recording {
                DB::afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                $this->tenancy->lock($tenantKey);

                return Recording::allowWrites(
                    fn (): Recording => $this->recordInTransaction($content, $parent, $creatorId, $tenantKey, $unsavedAttributes),
                );
            }, $this->attempts());
        } catch (Throwable $exception) {
            if (! $committed) {
                $this->restoreUnsaved($content, $unsavedAttributes);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function revise(Recording $recording, array $attributes): void
    {
        $creatorId = $this->creatorId();

        $this->changeSafely($recording, function () use ($recording, $attributes, $creatorId): void {
            $this->lockActive($recording);

            $current = $this->currentVersion($recording);
            $attributes = $this->contentAttributes($current, $attributes);

            if (! $this->changesVersionedColumns($current, $attributes)) {
                $this->saveExcludedChanges($recording, $current, $attributes, $creatorId);

                return;
            }

            $version = $current->replicate()
                ->fill($attributes);

            $version->save();

            $this->pointAt($recording, $version, RecordingAction::Updated, $creatorId);
        });
    }

    public function rollBackTo(Recording $recording, RecordingEvent $event): void
    {
        $this->ensureEventBelongsTo($recording, $event);

        $creatorId = $this->creatorId();

        $this->changeSafely($recording, function () use ($recording, $event, $creatorId): void {
            $this->lockActive($recording);

            if ($recording->isAtVersionOf($event)) {
                return;
            }

            $current = $this->currentVersion($recording);

            $version = $current->newQuery()
                ->findOrFail($event->recordable_id);

            $this->pointAt($recording, $version, RecordingAction::RolledBack, $creatorId);

            $this->copyExcludedColumns($current, $version);
        });
    }

    public function move(Recording $recording, ?Recording $parent): void
    {
        $this->ensureParentSaved($parent);

        $creatorId = $this->creatorId();

        $this->changeSafely($recording, function () use ($recording, $parent, $creatorId): void {
            $this->lockActive($recording);

            if ($this->isAlreadyUnder($recording, $parent)) {
                return;
            }

            $this->ensureInSameTenant($parent, $recording->tenantKey());

            $this->lockActiveParent($parent);

            $this->ensureNotOwnAncestor($recording, $parent);

            $this->reparent($recording, $parent, $creatorId);
        });
    }

    /**
     * @param  list<Recording>  $recordings
     */
    public function place(array $recordings, int $position): void
    {
        $first = $recordings[0] ?? null;

        if (! $first instanceof Recording) {
            return;
        }

        $this->ensureSameParent($first, $recordings);
        $this->ensureAllSaved($recordings);

        $this->changeSafely($first, function () use ($recordings, $first, $position): void {
            $this->lockAllActive($first, $recordings);

            $this->ensureSameParent($first, $recordings);

            $siblings = $this->lockSiblingsOf($first, $recordings);

            $siblings->splice(max(0, min($position, $siblings->count())), 0, $recordings);

            $this->numberInOrder($siblings);
        });
    }

    public function lockTenantOf(Recording $recording): void
    {
        $this->ensureInCurrentTenant($recording);

        $this->tenancy->lock($recording->tenantKey());
    }

    public function ensureInCurrentTenant(Recording $recording): void
    {
        $this->tenancy->ensureCurrentAllows($recording->tenantKey(), sprintf('Recording [%s] belongs to another tenant than the current one.', $recording->identifier()));
    }

    /**
     * @param  class-string<Model>  $type
     */
    public function touch(int|string|null $recordingId, string $type): void
    {
        $recording = Recordings::recordingModel()::make();
        $updatedAtColumn = $recording->getUpdatedAtColumn();

        if ($recordingId === null || $updatedAtColumn === null || ! $recording->usesTimestamps()) {
            return;
        }

        Recordings::recordings()
            ->ofType($type)
            ->whereKey($recordingId)
            ->when($this->tenancy->currentKey() === null, fn (Builder $query): Builder => $query->withoutTenant())
            ->toBase()
            ->update([
                $updatedAtColumn => Date::now(),
            ]);
    }

    /**
     * @param  list<int|string>  $added
     * @param  list<int|string>  $removed
     */
    public function recordLinkChanges(Recording $recording, string $link, array $added, array $removed): void
    {
        if ($added === [] && $removed === []) {
            return;
        }

        sort($added);

        sort($removed);

        $creatorId = $this->creatorId();

        Recording::allowWrites(fn () => $this->writeEvent($recording, RecordingAction::LinksChanged, $creatorId, payload: [
            'link' => $link,
            'added' => $added,
            'removed' => $removed,
        ]));
    }

    public function archive(Recording $recording): void
    {
        $creatorId = $this->creatorId();

        $this->changeSafely($recording, function () use ($recording, $creatorId): void {
            $this->lockActive($recording);

            $this->changeStatus($this->subtreeKeys($recording, withInactive: false), [
                'status' => RecordingStatus::Archived,
                'archived_root_id' => $recording->getKey(),
                'archived_at' => Date::now(),
            ]);

            $this->recordStatusChange($recording, RecordingAction::Archived, RecordingStatus::Active, $creatorId);
        });
    }

    public function restore(Recording $recording): void
    {
        $creatorId = $this->creatorId();

        $this->changeSafely($recording, function () use ($recording, $creatorId): void {
            $this->lockGroupRoot($recording, RecordingStatus::Archived);

            $this->ensureParentAllows($recording, RecordingStatus::Active);

            $this->changeStatus($this->groupKeys($recording), [
                'status' => RecordingStatus::Active,
                'archived_root_id' => null,
                'archived_at' => null,
            ]);

            $this->recordStatusChange($recording, RecordingAction::Restored, RecordingStatus::Archived, $creatorId);
        });
    }

    public function discard(Recording $recording, ?string $reason = null): void
    {
        $creatorId = $this->creatorId();

        $this->changeSafely($recording, function () use ($recording, $reason, $creatorId): void {
            $this->lockGroupRoot($recording, RecordingStatus::Archived);

            $nestedGroupRoots = $this->nestedGroupRoots($recording);

            $this->changeStatus([...$this->groupKeys($recording), ...$this->membersOfGroups($nestedGroupRoots)], [
                'status' => RecordingStatus::Discarded,
                'discarded_at' => Date::now(),
            ]);

            $this->recordStatusChange($recording, RecordingAction::Discarded, RecordingStatus::Archived, $creatorId, array_filter([
                'reason' => $reason,
                'nested_groups' => $nestedGroupRoots,
            ]));
        });
    }

    public function recoverDiscarded(Recording $recording): void
    {
        $creatorId = $this->creatorId();

        $this->changeSafely($recording, function () use ($recording, $creatorId): void {
            $this->lockGroupRoot($recording, RecordingStatus::Discarded);

            $this->ensureParentAllows($recording, RecordingStatus::Archived);

            $nestedGroupRoots = $this->groupsDiscardedWith($recording);

            $this->changeStatus([...$this->groupKeys($recording), ...$this->membersOfGroups($nestedGroupRoots)], [
                'status' => RecordingStatus::Archived,
                'discarded_at' => null,
            ]);

            $this->recordStatusChange($recording, RecordingAction::Recovered, RecordingStatus::Discarded, $creatorId, array_filter([
                'nested_groups' => $nestedGroupRoots,
            ]));
        });
    }

    public function lockActive(Recording $recording): void
    {
        $this->lockAndRefresh($recording);

        $this->ensureActive($recording);
    }

    public function lockAndRefresh(Recording $recording): void
    {
        $locked = $this->recordings()
            ->withInactive()
            ->whereKey($recording->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        $this->refreshFrom($recording, $locked);
    }

    public function ensureSaved(Recording $recording): void
    {
        if ($recording->isDirty()) {
            throw new LogicException('Save or discard the recording\'s unsaved changes first.');
        }
    }

    public function refetch(Recording $recording): void
    {
        $fresh = $this->recordings()
            ->withInactive()
            ->find($recording->getKey());

        if ($fresh instanceof Recording) {
            $this->refreshFrom($recording, $fresh);
        }

        if ($recording->relationLoaded('recordable')) {
            $recording->setRelation('recordable', $recording->recordable()
                ->first());
        }

        if ($recording->relationLoaded('parent')) {
            $recording->setRelation('parent', $recording->parent()
                ->first());
        }
    }

    protected function creatorId(): int|string|null
    {
        $creatorId = Context::get($this->creatorContextKey());

        $this->ensureCreatorKey($creatorId);

        if ($creatorId === null) {
            $this->ensureCreatorOptional();
        }

        return $creatorId;
    }

    /**
     * @param  array<string, mixed>  $unsavedAttributes
     */
    protected function recordInTransaction(Model&Versioned $content, ?Recording $parent, int|string|null $creatorId, int|string|null $tenantKey, array $unsavedAttributes): Recording
    {
        $this->restoreUnsaved($content, $unsavedAttributes);

        $this->ensureInSameTenant($parent, $tenantKey);

        $this->lockActiveParent($parent);

        $content->save();

        $this->ensureKeyFits($content);

        $recording = $this->recordings()
            ->forceCreate([
                'parent_id' => $parent?->getKey(),
                'root_id' => $this->rootIdUnder($parent),
                'recordable_type' => $content->getMorphClass(),
                'recordable_id' => $content->getKey(),
                'status' => RecordingStatus::Active,
                'position' => $this->nextPosition($parent, $tenantKey),
                'creator_id' => $creatorId,
            ]);

        $recording->setRelation('recordable', $content);

        $this->writeEvent($recording, RecordingAction::Created, $creatorId);

        return $recording;
    }

    protected function lockActiveParent(?Recording $parent): void
    {
        if (! $parent instanceof Recording) {
            return;
        }

        $this->lockAndRefresh($parent);

        $this->ensureParentActive($parent);
    }

    protected function rootIdUnder(?Recording $parent): int|string|null
    {
        if (! $parent instanceof Recording) {
            return null;
        }

        $parentRootId = $this->recordings()
            ->withInactive()
            ->whereKey($parent->getKey())
            ->value('root_id');

        return Recordings::nullableKey($parentRootId) ?? $parent->getKey();
    }

    protected function nextPosition(?Recording $parent, int|string|null $tenantKey): int
    {
        if (! $parent instanceof Recording) {
            $this->lockTopLevel();
        }

        $highestPosition = $this->siblingsIn($tenantKey)
            ->withInactive()
            ->where('parent_id', $parent?->getKey())
            ->max('position');

        return is_numeric($highestPosition) ? (int) $highestPosition + 1 : 0;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    protected function writeEvent(Recording $recording, RecordingAction $action, int|string|null $creatorId, int|string|null $previousRecordableId = null, ?array $payload = null): void
    {
        $recording->events()
            ->forceCreate([
                ...$this->tenantAttributesOf($recording),
                'creator_id' => $creatorId,
                'action' => $action,
                'previous_recordable_id' => $previousRecordableId,
                'recordable_id' => $recording->recordable_id,
                'payload' => $this->withDetails($payload),
            ]);
    }

    // Recordings are found by key or through their tree here, and a tree never
    // spans tenants, so the current tenant does not narrow these queries.
    /**
     * @return Builder<Recording>
     */
    protected function recordings(): Builder
    {
        return Recordings::recordings()
            ->withoutTenant();
    }

    // Top-level recordings share a null parent across tenants, so siblings
    // are always narrowed to the tenant that each of them belongs to.
    /**
     * @return Builder<Recording>
     */
    protected function siblingsIn(int|string|null $tenantKey): Builder
    {
        return $this->recordings()
            ->when($this->tenancy->isEnabled(), fn (Builder $query): Builder => $query->whereTenant($tenantKey));
    }

    /**
     * @param  Closure(): void  $change
     */
    protected function changeSafely(Recording $recording, Closure $change): void
    {
        $this->ensureSaved($recording);
        $this->ensureInCurrentTenant($recording);

        $tenantKey = $recording->tenantKey();
        $savedAttributes = $recording->getAttributes();

        try {
            DB::transaction(function () use ($tenantKey, $change): void {
                $this->tenancy->lock($tenantKey);

                Recording::allowWrites($change);
            }, $this->attempts());
        } catch (Throwable $exception) {
            $this->reload($recording, $savedAttributes);

            throw $exception;
        }
    }

    protected function currentVersion(Recording $recording): Model&Versioned
    {
        $current = $recording->recordable()
            ->lockForUpdate()
            ->firstOrFail();

        $this->ensureVersioned($current);

        $recording->setRelation('recordable', $current);

        return $current;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function contentAttributes(Model $current, array $attributes): array
    {
        return Arr::except($attributes, array_filter([
            $current->getKeyName(),
            $current->getCreatedAtColumn(),
            $current->getUpdatedAtColumn(),
        ]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function changesVersionedColumns(Model&Versioned $current, array $attributes): bool
    {
        return (clone $current)->fill($attributes)->versionedChanges() !== [];
    }

    // Columns kept out of versions still change in place, and each
    // change is written to history, so nothing about it is lost.
    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function saveExcludedChanges(Recording $recording, Model $current, array $attributes, int|string|null $creatorId): void
    {
        $current->fill($attributes);

        if (! $current->isDirty()) {
            return;
        }

        $changes = $this->changesOf($current);

        $current->save();

        $this->writeEvent($recording, RecordingAction::Updated, $creatorId, payload: [
            'changes' => $changes,
        ]);
    }

    /**
     * @return array<string, array{from: mixed, to: mixed}>
     */
    protected function changesOf(Model $content): array
    {
        $changes = [];

        foreach (array_keys($content->getDirty()) as $column) {
            $changes[$column] = [
                'from' => $content->getRawOriginal($column),
                'to' => $content->getAttributes()[$column] ?? null,
            ];
        }

        return $changes;
    }

    protected function pointAt(Recording $recording, Model $version, RecordingAction $action, int|string|null $creatorId): void
    {
        $this->ensureKeyFits($version);

        $previousRecordableId = $recording->recordable_id;

        $recording->forceFill([
            'recordable_id' => $version->getKey(),
        ])
            ->save();

        $recording->setRelation('recordable', $version);

        $this->writeEvent($recording, $action, $creatorId, $previousRecordableId);
    }

    protected function copyExcludedColumns(Model&Versioned $current, Model $version): void
    {
        $version->setRawAttributes(array_replace(
            $version->getAttributes(),
            Arr::only($current->getAttributes(), $current->excludedFromHistory()),
        ));

        if ($version->usesTimestamps()) {
            $version->touch();

            return;
        }

        if ($version->isDirty()) {
            $version->save();
        }
    }

    protected function isAlreadyUnder(Recording $recording, ?Recording $parent): bool
    {
        if ($parent instanceof Recording) {
            return $recording->isChildOf($parent);
        }

        return ! $recording->hasParent();
    }

    protected function reparent(Recording $recording, ?Recording $parent, int|string|null $creatorId): void
    {
        $previousParentId = $recording->parent_id;
        $previousRootId = $recording->root_id;

        $recording->forceFill([
            'parent_id' => $parent?->getKey(),
            'root_id' => $this->rootIdUnder($parent),
            'position' => $this->nextPosition($parent, $recording->tenantKey()),
        ])
            ->save();

        $this->moveSubtreeToRoot($recording, $previousRootId);

        $this->writeEvent($recording, RecordingAction::Moved, $creatorId, payload: [
            'parent_id' => [
                'from' => $previousParentId,
                'to' => $recording->parent_id,
            ],
        ]);

        $recording->setRelation('parent', $parent);
    }

    /**
     * @return list<int|string>
     */
    protected function subtreeKeys(Recording $root, bool $withInactive = true): array
    {
        $keys = [$root->getKey()];
        $parentKeys = $keys;

        while ($parentKeys !== []) {
            $parentKeys = $this->keysOf($this->recordings()
                ->when($withInactive, fn (Builder $query): Builder => $query->withInactive())
                ->whereIn('parent_id', $parentKeys)
                ->lockForUpdate()
                ->get());

            $this->ensureNotRevisited($keys, $parentKeys);

            $keys = [...$keys, ...$parentKeys];
        }

        return $keys;
    }

    /**
     * @param  list<Recording>  $moving
     * @return EloquentCollection<int, Recording>
     */
    protected function lockSiblingsOf(Recording $recording, array $moving): EloquentCollection
    {
        return $this->siblingsIn($recording->tenantKey())
            ->where('parent_id', $recording->parent_id)
            ->where('recordable_type', $recording->recordable_type)
            ->whereKeyNot(array_map(fn (Recording $movingRecording): int|string => $movingRecording->getKey(), $moving))
            ->orderBy('position')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  EloquentCollection<int, Recording>  $recordings
     */
    protected function numberInOrder(EloquentCollection $recordings): void
    {
        $recordings->values()->each(function (Recording $recording, int $index): void {
            if (! $recording->isAtPosition($index)) {
                $recording->forceFill([
                    'position' => $index,
                ])->save();
            }
        });
    }

    /**
     * @param  list<int|string>  $keys
     * @param  array<string, mixed>  $attributes
     */
    protected function changeStatus(array $keys, array $attributes): void
    {
        $this->recordings()
            ->withInactive()
            ->whereKey($keys)
            ->update($attributes);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    protected function recordStatusChange(Recording $root, RecordingAction $action, RecordingStatus $previousStatus, int|string|null $creatorId, array $details = []): void
    {
        $this->refreshStatus($root);

        $this->writeEvent($root, $action, $creatorId, payload: [
            'status' => [
                'from' => $previousStatus->value,
                'to' => $root->status->value,
            ],
            ...$details,
        ]);
    }

    /**
     * @return list<int|string>
     */
    protected function groupKeys(Recording $root): array
    {
        return $this->keysOf($this->recordings()
            ->withInactive()
            ->where('archived_root_id', $root->getKey())
            ->lockForUpdate()
            ->get());
    }

    /**
     * @return list<int|string>
     */
    protected function nestedGroupRoots(Recording $root): array
    {
        $nestedRoots = [];
        $visitedKeys = [$root->getKey()];
        $parentKeys = $visitedKeys;

        while ($parentKeys !== []) {
            $children = $this->recordings()
                ->withInactive()
                ->whereIn('parent_id', $parentKeys)
                ->lockForUpdate()
                ->get();

            $nestedRoots = [...$nestedRoots, ...$this->keysOf($this->archivedOnTheirOwn($children))];

            $parentKeys = $this->keysOf($children);

            $this->ensureNotRevisited($visitedKeys, $parentKeys);

            $visitedKeys = [...$visitedKeys, ...$parentKeys];
        }

        return $nestedRoots;
    }

    /**
     * @param  list<int|string>  $roots
     * @return list<int|string>
     */
    protected function membersOfGroups(array $roots): array
    {
        if ($roots === []) {
            return [];
        }

        return $this->keysOf($this->recordings()
            ->withInactive()
            ->whereIn('archived_root_id', $roots)
            ->lockForUpdate()
            ->get());
    }

    /**
     * @return list<int|string>
     */
    protected function groupsDiscardedWith(Recording $root): array
    {
        $discarded = $root->events()
            ->where('action', RecordingAction::Discarded)
            ->orderByDesc('id')
            ->first();

        $nestedRoots = $discarded?->payload['nested_groups'] ?? [];

        return is_array($nestedRoots) ? array_values(array_filter($nestedRoots, fn (mixed $key): bool => is_int($key) || is_string($key))) : [];
    }

    private function creatorContextKey(): string
    {
        return 'recording.creator_id';
    }

    private function restoreCreator(mixed $previousCreatorId): void
    {
        if ($previousCreatorId === null) {
            Context::forget($this->creatorContextKey());

            return;
        }

        Context::add($this->creatorContextKey(), $previousCreatorId);
    }

    private function systemContextKey(): string
    {
        return 'recording.system';
    }

    private function restoreSystem(mixed $previouslySystem): void
    {
        if ($previouslySystem === true) {
            return;
        }

        Context::forgetHidden($this->systemContextKey());
    }

    private function isRecordingAsSystem(): bool
    {
        return Context::getHidden($this->systemContextKey()) === true;
    }

    private function eventDetailsContextKey(): string
    {
        return 'recording.event_details';
    }

    /**
     * @return array<string, mixed>
     */
    private function eventDetails(): array
    {
        $details = Context::getHidden($this->eventDetailsContextKey());

        return is_array($details) ? $details : [];
    }

    private function restoreEventDetails(mixed $previousDetails): void
    {
        if ($previousDetails === null) {
            Context::forgetHidden($this->eventDetailsContextKey());

            return;
        }

        Context::addHidden($this->eventDetailsContextKey(), $previousDetails);
    }

    private function ensureNew(Model $content): void
    {
        if ($content->exists) {
            throw new LogicException('Only new content can be recorded. Revise an existing recording instead.');
        }
    }

    private function ensureEventBelongsTo(Recording $recording, RecordingEvent $event): void
    {
        if (! $event->isFor($recording)) {
            throw new LogicException('That history entry belongs to another recording.');
        }
    }

    private function ensureActive(Recording $recording): void
    {
        if ($recording->isArchived()) {
            throw new LogicException('Archived recordings cannot change. Restore them first.');
        }

        if ($recording->isDiscarded()) {
            throw new LogicException('Discarded recordings cannot change. Recover them first.');
        }
    }

    private function ensureParentActive(Recording $parent): void
    {
        if (! $parent->isActive()) {
            throw new LogicException('Nothing can be added to or moved into an archived or discarded recording.');
        }
    }

    /**
     * @phpstan-assert Versioned $content
     */
    private function ensureVersioned(Model $content): void
    {
        if (! $content instanceof Versioned) {
            throw new LogicException(sprintf('[%s] must implement Versioned to be recorded.', $content::class));
        }
    }

    /**
     * @phpstan-assert int|string|null $creatorId
     */
    private function ensureCreatorKey(mixed $creatorId): void
    {
        if ($creatorId !== null && Recordings::keyOf(Recordings::userModel(), $creatorId) !== $creatorId) {
            throw new LogicException(sprintf('Only someone with the same type of key as [%s] can be credited with changes.', Recordings::userModel()));
        }
    }

    // Every kind of content shares one column, so their keys must all be of the type the recording's own key is.
    private function ensureKeyFits(Model $content): void
    {
        $key = $content->getKey();

        $fits = Recordings::hasIntegerKeys() ? is_numeric($key) : is_string($key) && $key !== '';

        if (! $fits) {
            throw new LogicException(sprintf('[%s] must have the same type of key as [%s].', $content::class, Recordings::recordingModel()));
        }
    }

    private function ensureParentSaved(?Recording $parent): void
    {
        if ($parent instanceof Recording) {
            $this->ensureSaved($parent);
        }
    }

    private function ensureCreatorOptional(): void
    {
        if (Recordings::requiresCreator() && ! $this->isRecordingAsSystem()) {
            throw new LogicException('Nobody is set to record this change. Name who is making it with recordAs().');
        }
    }

    /**
     * @param  array<string, mixed>  $unsavedAttributes
     */
    private function restoreUnsaved(Model $content, array $unsavedAttributes): void
    {
        $content->exists = false;
        $content->wasRecentlyCreated = false;

        $content->setRawAttributes([], true);
        $content->setRawAttributes($unsavedAttributes);
    }

    private function refreshFrom(Recording $recording, Recording $fresh): void
    {
        $recording->setRawAttributes(array_replace($recording->getAttributes(), $fresh->getAttributes()), true);
    }

    // The tenant lock keeps top-level positions apart. With tenancy off there is
    // no tenant row, so the oldest top-level recording is locked instead, and
    // the highest position is read only once this change holds that lock.
    private function lockTopLevel(): void
    {
        if ($this->tenancy->isEnabled()) {
            return;
        }

        $this->recordings()
            ->withInactive()
            ->whereNull('parent_id')
            ->orderBy('id')
            ->limit(1)
            ->lockForUpdate()
            ->value('id');
    }

    // The package's own keys win, so a detail can never replace
    // what the event records, such as its change of status.
    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function withDetails(?array $payload): ?array
    {
        $details = $this->eventDetails();

        if ($details === []) {
            return $payload;
        }

        return [...$details, ...$payload ?? []];
    }

    /**
     * @return array<string, int|string|null>
     */
    private function tenantAttributesOf(Recording $recording): array
    {
        if (! $this->tenancy->isEnabled()) {
            return [];
        }

        return [
            $this->tenancy->column() => $recording->tenantKey(),
        ];
    }

    /**
     * @return positive-int
     */
    private function attempts(): int
    {
        return Recordings::transactionAttempts();
    }

    /**
     * @param  array<string, mixed>  $savedAttributes
     */
    private function reload(Recording $recording, array $savedAttributes): void
    {
        try {
            $this->refetch($recording);
        } catch (Throwable $exception) {
            $recording->setRawAttributes($savedAttributes, true);
            $recording->unsetRelation('recordable');
            $recording->unsetRelation('parent');

            Exceptions::report($exception);
        }
    }

    private function parentIdOf(int|string $recordingId): int|string|null
    {
        $parentId = $this->recordings()
            ->withInactive()
            ->whereKey($recordingId)
            ->sharedLock()
            ->value('parent_id');

        return Recordings::nullableKey($parentId);
    }

    private function moveSubtreeToRoot(Recording $recording, int|string|null $previousRootId): void
    {
        if ($recording->isRootedAt($previousRootId)) {
            return;
        }

        $descendantKeys = array_values(array_diff($this->subtreeKeys($recording), [$recording->getKey()]));

        if ($descendantKeys === []) {
            return;
        }

        $this->recordings()
            ->withInactive()
            ->whereKey($descendantKeys)
            ->update([
                'root_id' => $recording->rootKey(),
            ]);
    }

    /**
     * @param  EloquentCollection<int, Recording>  $recordings
     * @return list<int|string>
     */
    private function keysOf(EloquentCollection $recordings): array
    {
        return array_values($recordings->map(fn (Recording $recording): int|string => $recording->getKey())
            ->all());
    }

    /**
     * @param  list<Recording>  $recordings
     */
    private function ensureSameParent(Recording $first, array $recordings): void
    {
        foreach ($recordings as $recording) {
            if (! $recording->isSiblingOf($first)) {
                throw new LogicException('Only recordings of one type under one parent can be placed together.');
            }
        }
    }

    /**
     * @param  list<Recording>  $recordings
     */
    private function ensureAllSaved(array $recordings): void
    {
        foreach ($recordings as $recording) {
            $this->ensureSaved($recording);
        }
    }

    /**
     * @param  list<Recording>  $recordings
     */
    private function lockAllActive(Recording $first, array $recordings): void
    {
        foreach ($recordings as $recording) {
            $this->lockActive($recording);

            $this->ensureInCurrentTenant($recording);
            $this->tenancy->ensureSameTenant($recording->tenantKey(), $first->tenantKey(), sprintf('Recording [%s] belongs to another tenant than the current one.', $recording->identifier()));
        }
    }

    private function refreshStatus(Recording $root): void
    {
        $fresh = $this->recordings()
            ->withInactive()
            ->whereKey($root->getKey())
            ->firstOrFail();

        $columns = array_filter([
            'status',
            'archived_root_id',
            'archived_at',
            'discarded_at',
            $root->getUpdatedAtColumn(),
        ]);

        $root->setRawAttributes(array_replace($root->getAttributes(), Arr::only($fresh->getAttributes(), $columns)));

        $root->syncOriginalAttributes($columns);
    }

    private function lockGroupRoot(Recording $recording, RecordingStatus $expectedStatus): void
    {
        $this->lockAndRefresh($recording);

        $this->ensureHasStatus($recording, $expectedStatus);
        $this->ensureArchivedOnItsOwn($recording);
    }

    private function ensureHasStatus(Recording $recording, RecordingStatus $expectedStatus): void
    {
        if (! $recording->hasStatus($expectedStatus)) {
            throw new LogicException(match (true) {
                $expectedStatus === RecordingStatus::Discarded => 'Only discarded recordings can be recovered.',
                $recording->isDiscarded() => 'Discarded recordings must be recovered first.',
                default => 'Only archived recordings can be restored or discarded.',
            });
        }
    }

    private function ensureArchivedOnItsOwn(Recording $recording): void
    {
        if (! $recording->isArchivedOnItsOwn()) {
            throw new LogicException('This recording was archived along with another one. Restore or discard that one instead.');
        }
    }

    // A recording can't come back further than the item it belongs to, so it
    // is restored only under an active parent, and recovered only under a
    // parent that is itself still archived or active, never discarded.
    private function ensureParentAllows(Recording $recording, RecordingStatus $status): void
    {
        if (! $recording->hasParent()) {
            return;
        }

        $parent = $this->recordings()
            ->withInactive()
            ->whereKey($recording->parent_id)
            ->sharedLock()
            ->firstOrFail();

        if ($parent->isDiscarded()) {
            throw new LogicException('Recover the item this one belongs to first.');
        }

        if ($status === RecordingStatus::Active && $parent->isArchived()) {
            throw new LogicException('Restore the item this one belongs to first.');
        }
    }

    /**
     * @param  EloquentCollection<int, Recording>  $recordings
     * @return EloquentCollection<int, Recording>
     */
    private function archivedOnTheirOwn(EloquentCollection $recordings): EloquentCollection
    {
        return $recordings->filter(fn (Recording $recording): bool => $recording->isArchived() && $recording->isArchivedOnItsOwn());
    }

    private function ensureInSameTenant(?Recording $parent, int|string|null $tenantKey): void
    {
        if ($parent instanceof Recording) {
            $this->tenancy->ensureSameTenant($parent->tenantKey(), $tenantKey, 'A recording and its parent must belong to the same tenant.');
        }
    }

    private function ensureNotOwnAncestor(Recording $recording, ?Recording $parent): void
    {
        $ancestorId = $parent?->getKey();
        $visitedIds = [];

        while ($ancestorId !== null) {
            if ($ancestorId === $recording->getKey()) {
                throw new LogicException('A recording cannot move into itself or anything inside it.');
            }

            if (in_array($ancestorId, $visitedIds, true)) {
                throw new LogicException(sprintf('The recording tree loops back on itself at recording [%s].', $ancestorId));
            }

            $visitedIds[] = $ancestorId;

            $ancestorId = $this->parentIdOf($ancestorId);
        }
    }

    /**
     * @param  list<int|string>  $visitedKeys
     * @param  list<int|string>  $nextKeys
     */
    private function ensureNotRevisited(array $visitedKeys, array $nextKeys): void
    {
        $revisited = array_intersect($nextKeys, $visitedKeys);

        if ($revisited !== []) {
            throw new LogicException(sprintf('The recording tree loops back on itself at recording [%s].', reset($revisited)));
        }
    }
}
