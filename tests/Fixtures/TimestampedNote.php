<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Carbon\CarbonInterface;
use Haztakki\Recordings\Attributes\ExcludeFromHistory;
use Haztakki\Recordings\Concerns\Recordable;
use Haztakki\Recordings\Contracts\Versioned;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $name
 * @property string|null $body
 * @property int $view_count
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[ExcludeFromHistory(['view_count'])]
#[Unguarded]
class TimestampedNote extends Model implements Versioned
{
    use Recordable;
}
