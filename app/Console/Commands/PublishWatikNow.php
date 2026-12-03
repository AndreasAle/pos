<?php

namespace App\Console\Commands;

use App\Services\PlatformAgents\Seo\WatikWriter;
use Illuminate\Console\Command;

class PublishWatikNow extends Command
{
    protected $signature = 'yoka:watik-publish {--slot= : Kunci slot idempoten}';
    protected $description = 'Minta Watik meriset dan menerbitkan satu artikel sekarang';

    public function handle(WatikWriter $writer): int
    {
        $slot = (string) ($this->option('slot') ?: 'manual-'.now('Asia/Jakarta')->format('His'));
        $article = $writer->publish($slot);
        if (! $article) {
            $this->warn('Tidak ada artikel terbit: Watik nonaktif, slot sudah dipakai, atau batas dua artikel hari ini sudah tercapai.');
            return self::SUCCESS;
        }

        $this->info('WATIK_PUBLISHED '.route('articles.show', $article->slug));
        return self::SUCCESS;
    }
}
