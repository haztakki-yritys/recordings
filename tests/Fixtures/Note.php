<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Attributes\ExcludeFromHistory;
use Haztakki\Recordings\Concerns\Recordable;
use Haztakki\Recordings\Contracts\Versioned;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $name
 * @property int $view_count
 */
#[ExcludeFromHistory(['view_count'])]
#[Unguarded]
#[UsePolicy(NotePolicy::class)]
#[WithoutTimestamps]
class Note extends Model implements Versioned
{
    use Recordable;
}
