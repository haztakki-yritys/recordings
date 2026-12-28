<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests;

use Haztakki\Recordings\Identifiers\KeyIdentifier;
use Illuminate\Support\Facades\Config;

abstract class UlidKeyTestCase extends TestCase
{
    protected function configureKeyType(): void
    {
        $this->useKeys(ulids: true);
    }

    protected function configurePackage(): void
    {
        Config::set('haztakki-recordings.identifier', KeyIdentifier::class);
    }

    protected function schemaMode(): string
    {
        return 'key-identifier';
    }
}
