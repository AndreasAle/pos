<?php

namespace App\Console\Commands;

use App\Services\PlatformAgents\Seo\WatikSearchConsole;
use Illuminate\Console\Command;

class SyncWatikSearchConsole extends Command
{
    protected $signature = 'yoka:watik-search-console';
    protected $description = 'Sinkronkan sitemap, performa, dan status indeks Watik dengan Google Search Console';

    public function handle(WatikSearchConsole $searchConsole): int
    {
        $result = $searchConsole->sync();
        if (! ($result['connected'] ?? false)) {
            $this->error('WATIK_GSC_NOT_CONNECTED '.($result['reason'] ?? 'unknown'));
            return self::FAILURE;
        }
        $this->info('WATIK_GSC_SYNCED '.json_encode($result, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
