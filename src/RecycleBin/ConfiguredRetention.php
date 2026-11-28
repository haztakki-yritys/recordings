<?php

declare(strict_types=1);

namespace Haztakki\Recordings\RecycleBin;

use Haztakki\Recordings\Contracts\DecidesRecycleBinRetention;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;

/**
 * Reads retention from config for every tenant alike. Bind your own class to
 * read it from settings or let each tenant choose.
 */
class ConfiguredRetention implements DecidesRecycleBinRetention
{
    public function archivedRetentionInDays(?Model $tenant): ?int
    {
        $days = Config::get('haztakki-recordings.recycle_bin.archived_retention_in_days');

        return is_numeric($days) && (int) $days >= 1 ? (int) $days : null;
    }

    public function discardedRetentionInDays(?Model $tenant): int
    {
        $days = Config::get('haztakki-recordings.recycle_bin.discarded_retention_in_days');

        return is_numeric($days) && (int) $days >= 0 ? (int) $days : $this->defaultDiscardedRetentionInDays();
    }

    protected function defaultDiscardedRetentionInDays(): int
    {
        return 90;
    }
}
