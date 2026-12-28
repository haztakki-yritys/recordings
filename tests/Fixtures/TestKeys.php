<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignIdColumnDefinition;

// Which type of key the tests' own tables and models have, so every test runs with both.
class TestKeys
{
    public static bool $areUlids = false;

    public static function definePrimaryKey(Blueprint $table): void
    {
        static::$areUlids ? $table->ulid('id')->primary() : $table->id();
    }

    public static function defineForeignKey(Blueprint $table, string $column): ForeignIdColumnDefinition
    {
        return static::$areUlids ? $table->foreignUlid($column) : $table->foreignId($column);
    }
}
