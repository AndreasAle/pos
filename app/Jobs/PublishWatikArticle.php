<?php

namespace App\Jobs;

use App\Models\PlatformAiAgent;
use App\Services\PlatformAgents\Seo\WatikWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class PublishWatikArticle implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout = 240;
    public array $backoff = [60, 300];

    public function __construct(public string $slot) {}

    public function handle(WatikWriter $writer): void
    {
        $writer->publish($this->slot);
    }

    public function failed(Throwable $exception): void
    {
        $agent = PlatformAiAgent::where('key', 'seo')->first();
        if (! $agent) {
            return;
        }
        $agent->tasks()->create([
            'type' => 'seo_article',
            'title' => 'Artikel Watik gagal terbit · '.now('Asia/Jakarta')->format('d M Y H:i'),
            'summary' => 'Riset, validasi sumber, penulisan, atau pembuatan gambar tidak lolos sehingga artikel tidak dipublikasikan.',
            'recommendation' => 'Periksa koneksi dan log kegagalan, lalu jalankan ulang hanya setelah penyebabnya jelas.',
            'status' => 'rejected', 'risk' => 'medium', 'requires_approval' => false,
            'payload' => ['slot' => $this->slot],
            'error' => class_basename($exception).': '.mb_substr($exception->getMessage(), 0, 300),
        ]);
        $agent->messages()->create([
            'role' => 'assistant',
            'content' => 'Bos, slot artikel kali ini tidak aku terbitkan karena riset, sumber, isi, atau gambarnya belum lolos pemeriksaan. Aku pilih tidak memaksakan artikel yang kualitasnya meragukan. Detail teknisnya sudah masuk ke papan kerja.',
            'meta' => ['mode' => 'internal', 'proactive' => true, 'failed' => true],
        ]);
    }
}
