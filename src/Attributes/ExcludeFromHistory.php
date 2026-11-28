<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
readonly class ExcludeFromHistory
{
    /**
     * @param  list<string>  $columns
     */
    public function __construct(
        public array $columns,
    ) {}
}
