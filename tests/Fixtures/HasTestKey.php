<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUlids;

// Gives a model ULID keys only when the tests are run with them, so every test runs with both.
trait HasTestKey
{
    use HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return TestKeys::$areUlids ? [$this->getKeyName()] : [];
    }
}
