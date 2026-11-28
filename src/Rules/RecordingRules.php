<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Rules;

use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Validation rules that only count active recordings, and only those of the
 * current tenant when tenancy is on.
 */
class RecordingRules
{
    /**
     * @param  class-string<Model>  $type
     */
    public static function exists(string $type): Exists
    {
        return Rule::exists(Recordings::recordingsTable(), 'id')
            ->where('recordable_type', (new $type)->getMorphClass())
            ->where('status', RecordingStatus::Active->value)
            ->where(fn (Builder $query): Builder => static::inCurrentTenant($query, Recordings::recordingsTable()));
    }

    /**
     * @param  class-string<Model>  $type
     */
    public static function unique(string $type, string $column, ?Recording $ignore = null): Unique
    {
        $content = new $type;

        return Rule::unique($content->getTable(), $column)
            ->ignore($ignore?->recordable_id, $content->getKeyName())
            ->where(fn (Builder $query): Builder => $query->whereExists(fn (Builder $recordings): Builder => static::inCurrentTenant($recordings
                ->selectRaw('1')
                ->from(Recordings::recordingsTable())
                ->whereColumn(Recordings::recordingsColumn('recordable_id'), $content->qualifyColumn($content->getKeyName()))
                ->where(Recordings::recordingsColumn('recordable_type'), $content->getMorphClass())
                ->where(Recordings::recordingsColumn('status'), RecordingStatus::Active->value), Recordings::recordingsTable())));
    }

    protected static function inCurrentTenant(Builder $query, string $table): Builder
    {
        $tenancy = App::make(Tenancy::class);

        if (! $tenancy->isEnabled()) {
            return $query;
        }

        return $query->where("{$table}.{$tenancy->column()}", $tenancy->currentKey());
    }
}
