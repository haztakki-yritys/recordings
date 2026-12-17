<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests;

use Illuminate\Support\Facades\Config;

abstract class CustomTablesTestCase extends TestCase
{
    protected function configurePackage(): void
    {
        Config::set('haztakki-recordings.tables.recordings', 'content_recordings');
        Config::set('haztakki-recordings.tables.recording_events', 'content_recording_events');
    }

    protected function schemaMode(): string
    {
        return 'custom-tables';
    }
}
