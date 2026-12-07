<?php

namespace App\Jobs;

use App\Models\PlatformAiAgent;
use App\Models\PlatformAiTask;
use App\Services\PlatformAgents\Seo\WatikWriter;
use App\Services\PlatformAiOperations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class PublishWatikArticle implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 400;

    public function __construct(public string $slot) {}

    public function handle(PlatformAiOperations $operations): void
    {
        $agent = PlatformAiAgent::where('key', 'seo')->where('status', 'active')->first();
        if (! $agent || ! WatikWriter::ready() || WatikWriter::pendingDrafts() >= WatikWriter::MAX_PENDING_DRAFTS) {
            return;
        }
        $slot = now('Asia/Jakarta')->format('Y-m-d').'-'.$this->slot;
        $task = PlatformAiTask::firstOrCreate(['idempotency_key' => 'watik-'.$slot], [
            'platform_ai_agent_id' => $agent->id,
            'type' => 'seo_article',
            'title' => 'Draf artikel SEO rutin · '.now('Asia/Jakarta')->format('d M Y H:i'),
            'summary' => 'Riset peluang keyword terbaik yang belum pernah dibahas, tulis artikel mendalam, dan pilih foto relevan untuk direview Bos.',
            'status' => 'approved', 'risk' => 'low', 'requires_approval' => true,
            'payload' => ['slot' => $this->slot, 'stage' => 'drafting', 'scheduled' => true],
        ]);
        $operations->execute($task->id, $task->idempotency_key);
    }

    public function failed(Throwable $exception): void
    {
        $agent = PlatformAiAgent::where('key', 'seo')->first();
        if (! $agent) {
            return;
        }
        $agent->tasks()->create([
            'type' => 'seo_article',
            'title' => 'Draf artikel Watik gagal dibuat · '.now('Asia/Jakarta')->format('d M Y H:i'),
            'summary' => 'Riset, validasi sumber, penulisan, atau pembuatan gambar tidak lolos sehingga tidak ada draf yang diajukan.',
            'recommendation' => 'Periksa koneksi dan log kegagalan, lalu jalankan ulang hanya setelah penyebabnya jelas.',
            'status' => 'rejected', 'risk' => 'medium', 'requires_approval' => false,
            'payload' => ['slot' => $this->slot],
            'error' => class_basename($exception).': '.mb_substr($exception->getMessage(), 0, 300),
        ]);
        $agent->messages()->create([
            'role' => 'assistant',
            'content' => 'Bos, draf slot kali ini belum berhasil kubuat karena riset, sumber, isi, atau gambarnya belum lolos pemeriksaan. Detail teknisnya sudah masuk ke papan kerja.',
            'meta' => ['mode' => 'internal', 'proactive' => true, 'failed' => true],
        ]);
    }
}
