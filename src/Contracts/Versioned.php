<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Contracts;

use Haztakki\Recordings\Models\Recording;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;

interface Versioned
{
    /**
     * @return MorphOne<Recording, covariant Model>
     */
    public function recording(): MorphOne;

    /**
     * @return list<string>
     */
    public function excludedFromHistory(): array;

    /**
     * @return list<string>
     */
    public function versionedChanges(): array;
}
