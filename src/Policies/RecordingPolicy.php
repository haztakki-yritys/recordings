<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Policies;

use Haztakki\Recordings\Models\Recording;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class RecordingPolicy
{
    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $ability, array $arguments): bool
    {
        [$user, $recording] = $arguments + [null, null];

        if (! $user instanceof Model || ! $recording instanceof Recording) {
            return false;
        }

        $content = $this->contentOf($recording);

        if ($content === null) {
            return false;
        }

        return $this->contentPolicyAllows($ability, $user, $content, array_slice($arguments, 2));
    }

    protected function contentOf(Recording $recording): ?Model
    {
        if ($recording->relationLoaded('recordable')) {
            return $recording->getRelation('recordable');
        }

        return $recording->recordable()
            ->first();
    }

    // Asked through the gate, so that the content policy's before() and
    // denial responses apply just as they do for the content itself.
    /**
     * @param  array<int, mixed>  $extraArguments
     */
    protected function contentPolicyAllows(string $ability, Model $user, Model $content, array $extraArguments): bool
    {
        if (Gate::getPolicyFor($content) === null) {
            return false;
        }

        return Gate::forUser($user)->allows($ability, [$content, ...$extraArguments]);
    }
}
