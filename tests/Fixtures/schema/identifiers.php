<?php

declare(strict_types=1);

use Haztakki\Recordings\Recordings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tests switch identifier after migrating, as an application may, so every
// identifier column exists and may be empty for rows another one created.
return function (): void {
    foreach ([Recordings::recordingsTable(), Recordings::recordingEventsTable()] as $tableName) {
        Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
            if (! Schema::hasColumn($tableName, 'uuid')) {
                $table->uuid('uuid')->nullable()->unique();
            }

            if (Schema::hasColumn($tableName, 'ulid')) {
                $table->ulid('ulid')->nullable()->change();
            } else {
                $table->ulid('ulid')->nullable()->unique();
            }
        });
    }
};
