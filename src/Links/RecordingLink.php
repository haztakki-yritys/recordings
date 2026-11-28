<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Links;

use Illuminate\Database\Eloquent\Model;

/**
 * A many-to-many link between recordings, stored in a pivot table that holds
 * recording keys rather than content keys, so links survive new versions.
 */
readonly class RecordingLink
{
    /**
     * @param  class-string<Model>  $from
     * @param  class-string<Model>  $to
     * @param  array<string, mixed>  $where  fixed values every row of this link carries, such as a role column
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $table,
        public string $fromColumn,
        public string $toColumn,
        public array $where = [],
        public bool $timestamps = false,
    ) {}
}
