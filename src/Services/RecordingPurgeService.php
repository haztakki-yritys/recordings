<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Services;

use Haztakki\Recordings\Contracts\PurgesPhysicalStorage;
use Haztakki\Recordings\Events\RecordingsPurging;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;

class RecordingPurgeService
{
    public function __construct(
        protected RecordingService $recordingService,
        protected RecordingLinkService $recordingLinkService,
    ) {}

    public function purge(Recording $root): void
    {
        $this->ensureDiscarded($root);

        DB::transaction(function () use ($root): void {
            $withStoredFiles = $this->purgeRows($root);

            DB::afterCommit(fn () => $this->purgeStoredFiles($withStoredFiles));
        }, Recordings::transactionAttempts());
    }

    /**
     * @return list<PurgesPhysicalStorage>
     */
    protected function purgeRows(Recording $root): array
    {
        $this->recordingService->lockTenantOf($root);
        $this->lockDiscarded($root);

        $levels = $this->subtreeByDepth($root);
        $recordingIds = array_merge(...$levels);
        $versions = $this->versionsOf($recordingIds);
        $withStoredFiles = $this->versionsWithStoredFiles($versions);

        Event::dispatch(new RecordingsPurging($recordingIds));

        $this->recordingLinkService->forget($recordingIds);

        $this->detachGroupRoots($recordingIds);

        $this->deleteEvents($recordingIds);

        $this->deleteRecordingsLeafFirst($levels);

        $this->deleteVersions($versions);

        return $withStoredFiles;
    }

    /**
     * @return list<list<int|string>>
     */
    protected function subtreeByDepth(Recording $root): array
    {
        $levels = [[$root->getKey()]];

        while (true) {
            $children = $this->recordings()
                ->whereIn('parent_id', end($levels))
                ->lockForUpdate()
                ->pluck('id')
                ->map(Recordings::key(...))
                ->all();

            if ($children === []) {
                return $levels;
            }

            $levels[] = array_values($children);
        }
    }

    // Read before the events that list them are deleted.
    /**
     * @param  list<int|string>  $recordingIds
     * @return array<string, list<int|string>>
     */
    protected function versionsOf(array $recordingIds): array
    {
        $versions = [];

        $recordings = $this->recordings()
            ->whereKey($recordingIds)
            ->get(['id', 'recordable_type', 'recordable_id']);

        $eventVersions = $this->eventVersionsOf($recordingIds);

        foreach ($recordings as $recording) {
            $versions[$recording->recordable_type] = [
                ...$versions[$recording->recordable_type] ?? [],
                $recording->recordable_id,
                ...$eventVersions[$recording->getKey()] ?? [],
            ];
        }

        return array_map(fn (array $ids): array => array_values(array_unique($ids)), $versions);
    }

    // Loaded before the rows go, so their files can be removed once the
    // database change has committed and can no longer be rolled back.
    /**
     * @param  array<string, list<int|string>>  $versions
     * @return list<PurgesPhysicalStorage>
     */
    protected function versionsWithStoredFiles(array $versions): array
    {
        $withStoredFiles = [];

        foreach ($versions as $type => $ids) {
            $class = $this->classFor($type);

            if (is_a($class, PurgesPhysicalStorage::class, true)) {
                array_push($withStoredFiles, ...$this->storedFileVersions($class, $ids));
            }
        }

        return $withStoredFiles;
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<PurgesPhysicalStorage>
     */
    protected function storedFileVersions(string $class, array $ids): array
    {
        $versions = $this->contentQuery($class)
            ->whereKey($ids)
            ->get()
            ->all();

        return array_values(array_filter($versions, fn (Model $version): bool => $version instanceof PurgesPhysicalStorage));
    }

    /**
     * @param  list<int|string>  $recordingIds
     */
    protected function detachGroupRoots(array $recordingIds): void
    {
        $this->recordings()
            ->whereKey($recordingIds)
            ->toBase()
            ->update([
                'archived_root_id' => null,
            ]);
    }

    /**
     * @param  list<int|string>  $recordingIds
     */
    protected function deleteEvents(array $recordingIds): void
    {
        Recordings::recordingEvents()
            ->withoutTenant()
            ->whereIn('recording_id', $recordingIds)
            ->toBase()
            ->delete();
    }

    // InnoDB checks the parent key row by row, so the deepest level goes
    // first, and each level is deleted only once nothing points at it.
    /**
     * @param  list<list<int|string>>  $levels
     */
    protected function deleteRecordingsLeafFirst(array $levels): void
    {
        foreach (array_reverse($levels) as $level) {
            $this->recordings()
                ->whereKey($level)
                ->toBase()
                ->delete();
        }
    }

    /**
     * @param  array<string, list<int|string>>  $versions
     */
    protected function deleteVersions(array $versions): void
    {
        foreach ($versions as $type => $ids) {
            $this->contentQuery($this->classFor($type))
                ->whereKey($ids)
                ->toBase()
                ->delete();
        }
    }

    /**
     * @param  list<PurgesPhysicalStorage>  $versions
     */
    protected function purgeStoredFiles(array $versions): void
    {
        foreach ($versions as $version) {
            $version->purgePhysicalStorage();
        }
    }

    /**
     * @return Builder<Recording>
     */
    private function recordings(): Builder
    {
        return Recordings::recordings()
            ->withoutGlobalScopes();
    }

    /**
     * @param  list<int|string>  $recordingIds
     * @return array<int|string, list<int|string>>
     */
    private function eventVersionsOf(array $recordingIds): array
    {
        $versions = [];

        $events = Recordings::recordingEvents()
            ->withoutTenant()
            ->whereIn('recording_id', $recordingIds)
            ->toBase()
            ->get(['recording_id', 'recordable_id', 'previous_recordable_id']);

        foreach ($events as $event) {
            foreach ([$event->recordable_id, $event->previous_recordable_id] as $versionId) {
                if ($versionId !== null) {
                    $versions[Recordings::key($event->recording_id)][] = Recordings::key($versionId);
                }
            }
        }

        return $versions;
    }

    private function classFor(string $type): string
    {
        return Relation::getMorphedModel($type) ?? $type;
    }

    /**
     * @return Builder<Model>
     */
    private function contentQuery(string $class): Builder
    {
        $model = new $class;

        if (! $model instanceof Model) {
            throw new LogicException(sprintf('[%s] is not a content model.', $class));
        }

        return $model->newQueryWithoutScopes();
    }

    private function ensureDiscarded(Recording $root): void
    {
        if (! $root->isDiscarded()) {
            throw new LogicException('Only discarded recordings can be purged.');
        }
    }

    // Checked again under the lock, so an item that someone
    // recovered after it was loaded is never purged here.
    private function lockDiscarded(Recording $root): void
    {
        $this->recordingService->lockAndRefresh($root);

        $this->ensureDiscarded($root);
    }
}
