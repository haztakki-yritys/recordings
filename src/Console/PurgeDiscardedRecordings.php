<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Console;

use Haztakki\Recordings\Services\RecycleBinService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Lang;

#[Signature('recordings:purge {--dry-run : List what would be removed without removing anything}')]
#[Description('Delete expired Recycle Bin items forever and purge items whose retention period has passed.')]
class PurgeDiscardedRecordings extends Command
{
    public function handle(RecycleBinService $recycleBinService): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($recycleBinService->missesRegisteredTypes()) {
            $this->warn(Lang::get('haztakki-recordings::commands.purge.no_types'));
        }

        $discarded = $recycleBinService->discardExpiredArchived($dryRun);

        $purged = $recycleBinService->purgeExpired($dryRun);

        $this->info($this->summary($dryRun ? 'would_discard' : 'discarded', $discarded));

        $this->info($this->summary($dryRun ? 'would_purge' : 'purged', $purged));

        return self::SUCCESS;
    }

    protected function summary(string $key, int $count): string
    {
        return Lang::choice("haztakki-recordings::commands.purge.{$key}", $count, ['count' => $count]);
    }
}
