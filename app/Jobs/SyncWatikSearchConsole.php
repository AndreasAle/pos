<?php

namespace App\Jobs;

use App\Models\PlatformAiAgent;
use App\Services\PlatformAgents\Seo\WatikSearchConsole;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncWatikSearchConsole implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout = 240;
    public array $backoff = [60, 300];

    public function handle(WatikSearchConsole $searchConsole): void
    {
        $searchConsole->sync();
    }

    public function failed(Throwable $exception): void
    {
        $agent = PlatformAiAgent::where('key', 'seo')->first();
        if (! $agent) {
            return;
        }
        $agent->tasks()->create([
            'type' => 'seo_monitor',
            'title' => 'Sinkronisasi Search Console terhambat · '.now('Asia/Jakarta')->format('d M Y H:i'),
            'summary' => 'Watik belum dapat membaca data Google Search Console.',
            'recommendation' => 'Periksa izin service account, credential privat, dan status API Google.',
            'status' => 'rejected', 'risk' => 'medium', 'requires_approval' => false,
            'error' => class_basename($exception).': '.mb_substr($exception->getMessage(), 0, 300),
        ]);
    }
}
