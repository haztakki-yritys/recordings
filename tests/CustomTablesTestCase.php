<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests;

abstract class CustomTablesTestCase extends TestCase
{
    protected function configureTenancy($app): void
    {
        $app['config']->set('haztakki-recordings.tables.recordings', 'content_recordings');
        $app['config']->set('haztakki-recordings.tables.recording_events', 'content_recording_events');
    }

    protected function schemaMode(): string
    {
        return 'custom-tables';
    }
}
