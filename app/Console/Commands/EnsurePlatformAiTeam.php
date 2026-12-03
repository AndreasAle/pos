<?php

namespace App\Console\Commands;

use App\Models\PlatformAiAgent;
use App\Services\PlatformAiOperations;
use Illuminate\Console\Command;

class EnsurePlatformAiTeam extends Command
{
    protected $signature = 'yoka:ensure-ai-team';
    protected $description = 'Sinkronkan definisi anggota AI Team platform secara idempoten';

    public function handle(PlatformAiOperations $operations): int
    {
        $operations->ensureAgents();
        $this->info('AI Team siap: '.PlatformAiAgent::orderBy('id')->pluck('name')->join(', '));

        return self::SUCCESS;
    }
}
