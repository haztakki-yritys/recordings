<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Links;

use Illuminate\Database\Eloquent\Model;

readonly class RecordingLink
{
    /**
     * @param  class-string<Model>  $from
     * @param  class-string<Model>  $to
     * @param  array<string, mixed>  $where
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
