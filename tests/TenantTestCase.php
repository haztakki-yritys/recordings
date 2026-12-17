<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests;

use Haztakki\Recordings\Tests\Fixtures\CurrentTeam;
use Haztakki\Recordings\Tests\Fixtures\Team;
use Illuminate\Support\Facades\Config;

abstract class TenantTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CurrentTeam::$teamKey = null;
    }

    protected function configurePackage(): void
    {
        Config::set('haztakki-recordings.tenant.model', Team::class);
        Config::set('haztakki-recordings.tenant.resolver', CurrentTeam::class);
    }

    protected function schemaMode(): string
    {
        return 'tenant';
    }
}
