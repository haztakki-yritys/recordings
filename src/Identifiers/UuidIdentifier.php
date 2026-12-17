<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Identifiers;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;

class UuidIdentifier extends ColumnIdentifier
{
    public function defineColumn(Blueprint $table): void
    {
        $table->uuid($this->column())->unique();
    }

    protected function column(): string
    {
        return 'uuid';
    }

    protected function generate(): string
    {
        return (string) Str::uuid7();
    }

    protected function isValid(string $identifier): bool
    {
        return Str::isUuid($identifier);
    }
}
