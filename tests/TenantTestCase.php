<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests;

use Haztakki\Recordings\Tests\Fixtures\CurrentTeam;
use Haztakki\Recordings\Tests\Fixtures\Team;

abstract class TenantTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CurrentTeam::$teamKey = null;
    }

    protected function configureTenancy($app): void
    {
        $app['config']->set('haztakki-recordings.tenant.model', Team::class);
        $app['config']->set('haztakki-recordings.tenant.resolver', CurrentTeam::class);
    }

    protected function schemaMode(): string
    {
        return 'tenant';
    }
}
