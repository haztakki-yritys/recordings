<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Haztakki\Recordings\Models\Recording;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Queue\SerializesModels;

class CarriesRecordings
{
    use SerializesModels;

    /**
     * @param  Collection<int, Recording>  $recordings
     */
    public function __construct(
        public Recording $recording,
        public Collection $recordings,
    ) {}
}
