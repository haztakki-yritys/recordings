<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Concerns;

use Haztakki\Recordings\Attributes\ExcludeFromHistory;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use LogicException;
use ReflectionClass;

/**
 * @mixin Model
 */
trait Recordable
{
    /**
     * @var array<class-string, list<string>>
     */
    protected static array $excludedFromHistory = [];

    public static function bootRecordable(): void
    {
        static::creating(function (self $model): void {
            $model->ensureWritingThroughService();
        });

        static::updating(function (self $model): void {
            $model->ensureWritingThroughService();
        });

        static::deleting(function (self $model): never {
            throw new LogicException(sprintf('[%s] rows are only removed by purging their recording.', $model::class));
        });
    }

    /**
     * @return MorphOne<Recording, $this>
     */
    public function recording(): MorphOne
    {
        return $this->morphOne(Recordings::recordingModel(), 'recordable')
            ->withInactive()
            ->withoutTenant();
    }

    /**
     * @return list<string>
     */
    public function excludedFromHistory(): array
    {
        return self::$excludedFromHistory[static::class] ??= $this->declaredExclusions();
    }

    /**
     * @return list<string>
     */
    public function versionedChanges(): array
    {
        return array_values(array_diff(array_keys($this->getDirty()), $this->inPlaceColumns()));
    }

    /**
     * @return list<string>
     */
    protected function declaredExclusions(): array
    {
        $columns = [];
        $class = new ReflectionClass($this);

        while ($class !== false) {
            foreach ($class->getAttributes(ExcludeFromHistory::class) as $attribute) {
                $columns = [...$columns, ...$attribute->newInstance()->columns];
            }

            $class = $class->getParentClass();
        }

        return array_values(array_unique($columns));
    }

    /**
     * @return list<string>
     */
    protected function inPlaceColumns(): array
    {
        return array_values(array_filter([
            ...$this->excludedFromHistory(),
            $this->getUpdatedAtColumn(),
        ]));
    }

    private function ensureWritingThroughService(): void
    {
        if (! Recording::writesAllowed()) {
            throw new LogicException(sprintf('[%s] rows only change through RecordingService.', static::class));
        }
    }
}
