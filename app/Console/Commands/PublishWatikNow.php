<?php

namespace App\Console\Commands;

use App\Jobs\PublishWatikArticle;
use App\Models\PlatformAiTask;
use Illuminate\Console\Command;

class PublishWatikNow extends Command
{
    protected $signature = 'yoka:watik-publish {--slot= : Kunci slot idempoten}';
    protected $description = 'Minta Watik meriset dan menyiapkan satu draf artikel untuk direview';

    public function handle(): int
    {
        $slot = (string) ($this->option('slot') ?: 'manual-'.now('Asia/Jakarta')->format('His'));
        PublishWatikArticle::dispatchSync($slot);
        $task = PlatformAiTask::where('idempotency_key', 'watik-'.now('Asia/Jakarta')->format('Y-m-d').'-'.$slot)->first();
        if (! $task) {
            $this->warn('Draf tidak dibuat: Watik nonaktif atau terlalu banyak draf belum direview.');
            return self::SUCCESS;
        }

        $this->info('WATIK_DRAFT_TASK '.$task->id);
        return self::SUCCESS;
    }
}
