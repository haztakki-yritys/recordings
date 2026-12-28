<?php

declare(strict_types=1);

use Haztakki\Recordings\Recordings;
use Haztakki\Recordings\Tests\Fixtures\TestKeys;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return function (): void {
    Schema::create('notes', function (Blueprint $table): void {
        TestKeys::definePrimaryKey($table);

        $table->string('name');
        $table->unsignedInteger('view_count')->default(0);
    });

    Schema::create('tags', function (Blueprint $table): void {
        TestKeys::definePrimaryKey($table);

        $table->string('name');
    });

    Schema::create('attachments', function (Blueprint $table): void {
        TestKeys::definePrimaryKey($table);

        $table->string('path');
    });

    Schema::create('note_tag', function (Blueprint $table): void {
        TestKeys::defineForeignKey($table, 'note_id')->constrained(Recordings::recordingsTable())->restrictOnDelete();
        TestKeys::defineForeignKey($table, 'tag_id')->constrained(Recordings::recordingsTable())->restrictOnDelete();

        $table->string('role')->default('label');

        $table->primary([
            'note_id',
            'tag_id',
            'role',
        ]);
    });
};
