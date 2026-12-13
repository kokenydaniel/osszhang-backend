<?php

namespace App\Console\Commands;

use App\Services\ScheduledShopifySyncService;
use Illuminate\Console\Command;

class SyncShopifyImports extends Command
{
    protected $signature = 'shopify:sync-scheduled';

    protected $description = 'Import Shopify orders for households with automatic sync enabled';

    public function handle(ScheduledShopifySyncService $sync): int
    {
        $stats = $sync->run();

        $this->info(sprintf(
            'Shopify sync finished (%d synced, %d failed, %d skipped).',
            $stats['synced'],
            $stats['failed'],
            $stats['skipped'],
        ));

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
