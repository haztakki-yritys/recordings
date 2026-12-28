<?php

declare(strict_types=1);

use Haztakki\Recordings\Tests\Fixtures\TestKeys;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return function (): void {
    Schema::create('timestamped_notes', function (Blueprint $table): void {
        TestKeys::definePrimaryKey($table);

        $table->string('name');
        $table->text('body')->nullable();
        $table->unsignedInteger('view_count')->default(0);

        $table->timestamps();
    });
};
