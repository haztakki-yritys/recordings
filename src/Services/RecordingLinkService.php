<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Services;

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Links\RecordingLink;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use LogicException;

class RecordingLinkService
{
    /**
     * @var array<string, RecordingLink>
     */
    protected array $links = [];

    public function __construct(
        protected RecordingService $recordingService,
        protected Tenancy $tenancy,
    ) {}

    public function define(string $name, RecordingLink $link): void
    {
        $this->links[$name] = $link;
    }

    /**
     * @return array<string, RecordingLink>
     */
    public function definitions(): array
    {
        return $this->links;
    }

    public function definition(string $name): RecordingLink
    {
        return $this->links[$name] ?? throw new LogicException(sprintf('No recording link named [%s] is defined.', $name));
    }

    /**
     * @return Builder<Recording>
     */
    public function linked(string $name, Recording $from): Builder
    {
        $link = $this->definition($name);

        return Recordings::recordings()
            ->ofType($link->to)
            ->whereIn(Recordings::recordingsColumn('id'), $this->rowsOf($link)
                ->where($link->fromColumn, $from->getKey())
                ->select($link->toColumn))
            ->with('recordable');
    }

    /**
     * @param  iterable<Recording>  $from
     * @return array<int|string, Collection<int, Recording>>
     */
    public function linkedToEach(string $name, iterable $from): array
    {
        $link = $this->definition($name);
        $fromKeys = $this->keysOf($from);

        if ($fromKeys === []) {
            return [];
        }

        $rows = $this->rowsOf($link)
            ->whereIn($link->fromColumn, $fromKeys)
            ->get([$link->fromColumn, $link->toColumn]);

        return $this->groupByFrom($link, $fromKeys, $rows->all(), $this->linkedRecordings($link, $this->toKeysIn($link, $rows->all())));
    }

    /**
     * @param  Builder<Recording>  $query
     * @return Builder<Recording>
     */
    public function withCount(string $name, Builder $query, string $as): Builder
    {
        $link = $this->definition($name);

        return $query->addSelect([
            $as => $this->rowsOf($link)
                ->selectRaw('count(*)')
                ->whereColumn("{$link->table}.{$link->fromColumn}", Recordings::recordingsColumn('id'))
                ->whereExists(fn (QueryBuilder $linked): QueryBuilder => $this->listedRecordings($link, $linked)),
        ]);
    }

    // Only links that linked() lists can be removed. Links to archived
    // recordings stay as they are, so they come back on a restore.
    /**
     * @param  list<int|string>  $toKeys
     */
    public function sync(string $name, Recording $from, array $toKeys): void
    {
        $link = $this->definition($name);
        $toKeys = array_values(array_unique(array_map(Recordings::key(...), $toKeys)));

        $this->recordingService->ensureSaved($from);
        $this->ensureFromType($link, $from);

        DB::transaction(function () use ($name, $link, $from, $toKeys): void {
            $this->recordingService->lockTenantOf($from);
            $this->recordingService->lockActive($from);

            $this->ensureLinkable($link, $from, $toKeys);

            $existing = $this->linkedKeysOf($link, $from);
            $removed = array_values(array_diff($this->listedAmong($link, $existing), $toKeys));
            $added = array_values(array_diff($toKeys, $existing));

            $this->unlink($link, $from, $removed);

            $this->link($link, $from, $added);

            $this->recordingService->recordLinkChanges($from, $name, $added, $removed);
        }, Recordings::transactionAttempts());
    }

    /**
     * @param  list<int|string>  $recordingIds
     */
    public function forget(array $recordingIds): void
    {
        if ($recordingIds === []) {
            return;
        }

        foreach ($this->links as $link) {
            $this->rowsOf($link)
                ->where(fn (QueryBuilder $query): QueryBuilder => $query->whereIn($link->fromColumn, $recordingIds)
                    ->orWhereIn($link->toColumn, $recordingIds))
                ->delete();
        }
    }

    protected function listedRecordings(RecordingLink $link, QueryBuilder $linked): QueryBuilder
    {
        return $linked->from(Recordings::recordingsTable(), 'linked_recordings')
            ->whereColumn('linked_recordings.id', "{$link->table}.{$link->toColumn}")
            ->where('linked_recordings.recordable_type', (new $link->to)->getMorphClass())
            ->where('linked_recordings.status', RecordingStatus::Active->value);
    }

    protected function rowsOf(RecordingLink $link): QueryBuilder
    {
        return DB::table($link->table)
            ->where($link->where);
    }

    /**
     * @param  list<int|string>  $toKeys
     * @return SupportCollection<int|string, Recording>
     */
    protected function linkedRecordings(RecordingLink $link, array $toKeys): SupportCollection
    {
        return Recordings::recordings()
            ->ofType($link->to)
            ->whereKey($toKeys)
            ->with('recordable')
            ->get()
            ->keyBy(fn (Recording $recording): int|string => $recording->getKey());
    }

    /**
     * @return list<int|string>
     */
    protected function linkedKeysOf(RecordingLink $link, Recording $from): array
    {
        $keys = $this->rowsOf($link)
            ->where($link->fromColumn, $from->getKey())
            ->lockForUpdate()
            ->pluck($link->toColumn)
            ->all();

        return array_values(array_map(Recordings::key(...), $keys));
    }

    /**
     * @param  list<int|string>  $keys
     * @return list<int|string>
     */
    protected function listedAmong(RecordingLink $link, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $listed = Recordings::recordings()
            ->withoutTenant()
            ->ofType($link->to)
            ->whereKey($keys)
            ->pluck('id')
            ->all();

        return array_values(array_map(Recordings::key(...), $listed));
    }

    /**
     * @param  list<int|string>  $removed
     */
    protected function unlink(RecordingLink $link, Recording $from, array $removed): void
    {
        if ($removed === []) {
            return;
        }

        $this->rowsOf($link)
            ->where($link->fromColumn, $from->getKey())
            ->whereIn($link->toColumn, $removed)
            ->delete();
    }

    /**
     * @param  list<int|string>  $added
     */
    protected function link(RecordingLink $link, Recording $from, array $added): void
    {
        if ($added === []) {
            return;
        }

        DB::table($link->table)->insert(array_map(fn (int|string $toKey): array => [
            ...$link->where,
            $link->fromColumn => $from->getKey(),
            $link->toColumn => $toKey,
            ...$this->timestampsFor($link),
        ], $added));
    }

    /**
     * @return array<string, mixed>
     */
    protected function timestampsFor(RecordingLink $link): array
    {
        if (! $link->timestamps) {
            return [];
        }

        $now = Date::now();

        return [
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param  array<int, object>  $rows
     * @return list<int|string>
     */
    private function toKeysIn(RecordingLink $link, array $rows): array
    {
        return array_values(array_unique(array_map(fn (object $row): int|string => Recordings::key($row->{$link->toColumn}), $rows)));
    }

    /**
     * @param  list<int|string>  $fromKeys
     * @param  array<int, object>  $rows
     * @param  SupportCollection<int|string, Recording>  $linked
     * @return array<int|string, Collection<int, Recording>>
     */
    private function groupByFrom(RecordingLink $link, array $fromKeys, array $rows, SupportCollection $linked): array
    {
        $grouped = array_fill_keys($fromKeys, []);

        foreach ($rows as $row) {
            $recording = $linked->get(Recordings::key($row->{$link->toColumn}));

            if ($recording instanceof Recording) {
                $grouped[Recordings::key($row->{$link->fromColumn})][] = $recording;
            }
        }

        return array_map(fn (array $recordings): Collection => new Collection($recordings), $grouped);
    }

    private function ensureFromType(RecordingLink $link, Recording $from): void
    {
        if (! $from->isA($link->from)) {
            throw new LogicException(sprintf('Recording [%s] holds a [%s], so it cannot use a link from [%s].', $from->identifier(), $from->recordable_type, $link->from));
        }
    }

    /**
     * @param  iterable<Recording>  $recordings
     * @return list<int|string>
     */
    private function keysOf(iterable $recordings): array
    {
        $keys = [];

        foreach ($recordings as $recording) {
            $keys[] = $recording->getKey();
        }

        return array_values(array_unique($keys));
    }

    // Every linked recording must exist, hold the link's type, and belong to
    // the same tenant, so that a link never reaches into another tenant.
    /**
     * @param  list<int|string>  $toKeys
     */
    private function ensureLinkable(RecordingLink $link, Recording $from, array $toKeys): void
    {
        if ($toKeys === []) {
            return;
        }

        $linkable = Recordings::recordings()
            ->withoutTenant()
            ->withInactive()
            ->ofType($link->to)
            ->whereKey($toKeys)
            ->when($this->tenancy->isEnabled(), fn (Builder $query): Builder => $query->whereTenant($from->tenantKey()))
            ->count();

        if ($linkable !== count($toKeys)) {
            throw new LogicException(sprintf('Only [%s] recordings in the same tenant can be linked to recording [%s].', $link->to, $from->identifier()));
        }
    }
}
