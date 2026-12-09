<?php

namespace App\Console\Commands;

use App\Services\EntraUnavailable;
use App\Services\RemoteOwners;
use Illuminate\Console\Command;

/**
 * Self-service remote (/my): give owner rows that have no Entra object ID yet
 * one, from Microsoft Graph (docs/self-service-remote.md). Rows the migration
 * could not resolve (Graph down or not consented then) grant nothing until
 * this runs. Scheduled hourly; safe to run by hand.
 */
class ResolveRemoteOwners extends Command
{
    protected $signature = 'cortendesk:remote-owners:resolve';

    protected $description = 'Resolve self-service remote owners to Entra object IDs';

    public function handle(): int
    {
        try {
            $result = RemoteOwners::resolvePending();
        } catch (EntraUnavailable $e) {
            $this->error('Microsoft Graph unavailable: '.$e->getMessage());

            return self::FAILURE;
        }
        if (array_sum($result) > 0) {
            $this->info(sprintf('Resolved %d, unresolved %d, duplicates removed %d.', $result['resolved'], $result['unresolved'], $result['duplicates']));
        }

        return self::SUCCESS;
    }
}
