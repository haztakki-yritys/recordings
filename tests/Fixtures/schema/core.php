<?php

declare(strict_types=1);

use Haztakki\Recordings\Recordings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each file in this folder returns a closure that adds fixture tables after
 * the package's own tables exist.
 */
return function (): void {
    Schema::create('notes', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->unsignedInteger('view_count')->default(0);
    });

    Schema::create('tags', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    Schema::create('attachments', function (Blueprint $table): void {
        $table->id();
        $table->string('path');
    });

    Schema::create('note_tag', function (Blueprint $table): void {
        $table->foreignId('note_id')->constrained(Recordings::recordingsTable())->restrictOnDelete();
        $table->foreignId('tag_id')->constrained(Recordings::recordingsTable())->restrictOnDelete();
        $table->string('role')->default('label');

        $table->primary([
            'note_id',
            'tag_id',
            'role',
        ]);
    });
};
