<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Rules;

use Closure;
use Haztakki\Recordings\Enums\RecordingStatus;
use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tenancy\Tenancy;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

/**
 * Passes when the value is the configured identifier of an active
 * recording of the given type, in the current tenant when tenancy
 * is on. A value that can't be an identifier simply fails.
 */
class ExistingRecording implements ValidationRule
{
    /**
     * @param  class-string<Model>  $type
     */
    public function __construct(protected string $type) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->exists($value)) {
            $fail('validation.exists')->translate();
        }
    }

    protected function exists(mixed $value): bool
    {
        $keys = Recording::keysFromIdentifiers([$value]);

        if ($keys === []) {
            return false;
        }

        return DB::table(Recordings::recordingsTable())
            ->whereIn('id', $keys)
            ->where('recordable_type', (new $this->type)->getMorphClass())
            ->where('status', RecordingStatus::Active->value)
            ->when($this->tenancy()->isEnabled(), fn (Builder $query): Builder => $query->where($this->tenancy()->column(), $this->tenancy()->currentKey()))
            ->exists();
    }

    protected function tenancy(): Tenancy
    {
        return App::make(Tenancy::class);
    }
}
