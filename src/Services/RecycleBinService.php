<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Services;

use Closure;
use Haztakki\Recordings\Contracts\DecidesRecycleBinRetention;
use Haztakki\Recordings\Contracts\DecidesRecycleBinVisibility;
use Haztakki\Recordings\Enums\RecordingAction;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Events\RecycleBinChanged;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Throwable;

class RecycleBinService
{
    /**
     * @var array<string, array{label: string}>
     */
    protected array $types = [];

    public function __construct(
        protected RecordingService $recordingService,
        protected RecordingPurgeService $recordingPurgeService,
        protected Tenancy $tenancy,
    ) {}

    /**
     * @param  class-string<Model>  $recordableClass
     */
    public function register(string $recordableClass, string $label): void
    {
        $this->types[(new $recordableClass)->getMorphClass()] = [
            'label' => $label,
        ];
    }

    /**
     * @return array<string, array{label: string}>
     */
    public function types(): array
    {
        return $this->types;
    }

    public function missesRegisteredTypes(): bool
    {
        return $this->types === [] && Recordings::recordings()
            ->withoutTenant()
            ->onlyArchived()
            ->exists();
    }

    /**
     * @return Builder<Recording>
     */
    public function archivedRoots(): Builder
    {
        return Recordings::recordings()
            ->onlyArchived()
            ->whereIn(Recordings::recordingsColumn('recordable_type'), array_keys($this->types))
            ->whereColumn(Recordings::recordingsColumn('archived_root_id'), Recordings::recordingsColumn('id'))
            ->where(fn (Builder $query): Builder => $query->whereNull(Recordings::recordingsColumn('parent_id'))
                ->orWhereExists(fn (QueryBuilder $parents): QueryBuilder => $this->parentsWithStatus($parents, RecordingStatus::Active)))
            ->addSelect(['archived_by_id' => $this->archivedBy()]);
    }

    /**
     * @return Builder<Recording>
     */
    public function archivedRootsVisibleTo(Model $user): Builder
    {
        $query = $this->archivedRoots();

        $this->visibility()->limitToVisible($query, $user);

        return $query;
    }

    // With no current tenant, as in a scheduled command, an item of any tenant
    // may be checked. With one set, only that tenant's items are visible.
    public function isVisibleTo(Model $user, Recording $recording): bool
    {
        $currentKey = $this->tenancy->currentKey();

        return $this->archivedRootsVisibleTo($user)
            ->withoutTenant()
            ->when($currentKey !== null, fn (Builder $query): Builder => $query->whereTenant((int) $currentKey))
            ->whereKey($recording->getKey())
            ->exists();
    }

    public function archivedBy(): QueryBuilder
    {
        return Recordings::recordingEvents()
            ->withoutTenant()
            ->whereColumn(Recordings::recordingEventsColumn('recording_id'), Recordings::recordingsColumn('id'))
            ->where(Recordings::recordingEventsColumn('action'), RecordingAction::Archived)
            ->latest(Recordings::recordingEventsColumn('id'))
            ->limit(1)
            ->select(Recordings::recordingEventsColumn('creator_id'))
            ->toBase();
    }

    /**
     * @param  iterable<Recording>  $recordings
     */
    public function restore(iterable $recordings): int
    {
        return $this->changeEachInRecycleBin($recordings, function (Recording $recording): void {
            $this->recordingService->restore($recording);
        });
    }

    /**
     * @param  iterable<Recording>  $recordings
     */
    public function deleteForever(iterable $recordings, ?string $reason = null): int
    {
        $retentionByTenant = [];

        return $this->changeEachInRecycleBin($recordings, function (Recording $recording) use ($reason, &$retentionByTenant): void {
            $retentionInDays = $retentionByTenant[(string) $recording->tenantKey()] ??= $this->retention()->discardedRetentionInDays($this->tenantOf($recording));

            $this->discard($recording, $retentionInDays, $reason);
        });
    }

    public function discardExpiredArchived(bool $dryRun = false): int
    {
        return $this->forEachTenant(function (?Model $tenant) use ($dryRun): int {
            $days = $this->retention()->archivedRetentionInDays($tenant);

            if ($days === null) {
                return 0;
            }

            $discardedRetentionInDays = $this->retention()->discardedRetentionInDays($tenant);

            return $this->countSafely(
                $this->expiredArchivedRoots($tenant, $days),
                $dryRun,
                fn (Recording $root) => $this->recordingService->recordAsSystem(fn () => $this->discard($root, $discardedRetentionInDays)),
            );
        });
    }

    public function purgeExpired(bool $dryRun = false): int
    {
        return $this->forEachTenant(fn (?Model $tenant): int => $this->countSafely(
            $this->expiredDiscardedRoots($tenant, $this->retention()->discardedRetentionInDays($tenant)),
            $dryRun,
            fn (Recording $root) => $this->recordingPurgeService->purge($root),
        ));
    }

    // With no retention the rows go at once and in the same transaction, so a
    // failed purge, such as one blocked by a foreign key, leaves the item
    // in the Recycle Bin and reloads the recording to show it there.
    protected function discard(Recording $recording, int $retentionInDays, ?string $reason = null): void
    {
        if ($retentionInDays > 0) {
            $this->recordingService->discard($recording, $reason);

            return;
        }

        try {
            DB::transaction(function () use ($recording, $reason): void {
                $this->recordingService->discard($recording, $reason);

                $this->recordingPurgeService->purge($recording);
            });
        } catch (Throwable $exception) {
            $this->recordingService->refetch($recording);

            throw $exception;
        }
    }

    /**
     * @param  iterable<Recording>  $recordings
     * @param  Closure(Recording): void  $change
     */
    protected function changeEachInRecycleBin(iterable $recordings, Closure $change): int
    {
        $changed = 0;

        foreach ($this->stillInRecycleBin($recordings) as $recording) {
            if ($this->changeSafely($recording, $change)) {
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * @param  iterable<Recording>  $recordings
     * @return EloquentCollection<int, Recording>
     */
    protected function stillInRecycleBin(iterable $recordings): EloquentCollection
    {
        $keys = [];

        foreach ($recordings as $recording) {
            $keys[] = $recording->getKey();
        }

        // Someone else may have restored or deleted an item a moment ago.
        return $this->archivedRoots()
            ->whereKey($keys)
            ->get();
    }

    /**
     * @return Builder<Recording>
     */
    protected function expiredArchivedRoots(?Model $tenant, int $days): Builder
    {
        return $this->archivedRoots()
            ->withoutTenant()
            ->when($tenant !== null, fn (Builder $query): Builder => $query->whereTenant($tenant))
            ->where(Recordings::recordingsColumn('archived_at'), '<=', Date::now()->subDays($days));
    }

    /**
     * @return Builder<Recording>
     */
    protected function expiredDiscardedRoots(?Model $tenant, int $days): Builder
    {
        return Recordings::recordings()
            ->withoutGlobalScopes()
            ->when($tenant !== null, fn (Builder $query): Builder => $query->whereTenant($tenant))
            ->where(Recordings::recordingsColumn('status'), RecordingStatus::Discarded)
            ->where(Recordings::recordingsColumn('discarded_at'), '<=', Date::now()->subDays($days))
            ->whereNotExists(fn (QueryBuilder $parents): QueryBuilder => $this->parentsWithStatus($parents, RecordingStatus::Discarded));
    }

    // Resolved on each use, so a binding or configuration change applies at once.
    protected function visibility(): DecidesRecycleBinVisibility
    {
        return App::make(DecidesRecycleBinVisibility::class);
    }

    protected function retention(): DecidesRecycleBinRetention
    {
        return App::make(DecidesRecycleBinRetention::class);
    }

    private function parentsWithStatus(QueryBuilder $parents, RecordingStatus $status): QueryBuilder
    {
        return $parents->from(Recordings::recordingsTable(), 'parents')
            ->whereColumn('parents.id', Recordings::recordingsColumn('parent_id'))
            ->where('parents.status', $status->value);
    }

    // Skips an item that cannot change, such as one restored by someone else a
    // moment ago or one whose purge failed, rather than failing the batch.
    /**
     * @param  Closure(Recording): void  $change
     */
    private function changeSafely(Recording $recording, Closure $change): bool
    {
        try {
            $change($recording);
        } catch (Throwable $exception) {
            Exceptions::report($exception);

            return false;
        }

        Event::dispatch(new RecycleBinChanged($recording));

        return true;
    }

    /**
     * @param  Closure(?Model): int  $callback
     */
    private function forEachTenant(Closure $callback): int
    {
        $tenantModel = $this->tenancy->modelClass();

        if ($tenantModel === null) {
            return $callback(null);
        }

        $count = 0;

        foreach ($tenantModel::query()->lazyById() as $tenant) {
            $count += $this->tenancy->runAs($tenant->getKey(), fn (): int => $callback($tenant));
        }

        return $count;
    }

    /**
     * @param  Builder<Recording>  $roots
     * @param  Closure(Recording): mixed  $change
     */
    private function countSafely(Builder $roots, bool $dryRun, Closure $change): int
    {
        $count = 0;

        foreach ($roots->lazyById() as $root) {
            if ($dryRun || $this->runSafely($root, $change)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  Closure(Recording): mixed  $change
     */
    private function runSafely(Recording $root, Closure $change): bool
    {
        try {
            $change($root);
        } catch (Throwable $exception) {
            Exceptions::report($exception);

            return false;
        }

        return true;
    }

    private function tenantOf(Recording $recording): ?Model
    {
        if (! $this->tenancy->isEnabled()) {
            return null;
        }

        return $recording->tenant()
            ->first();
    }
}
