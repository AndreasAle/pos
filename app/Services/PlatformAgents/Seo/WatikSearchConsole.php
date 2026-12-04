<?php

namespace App\Services\PlatformAgents\Seo;

use App\Models\PlatformActivityLog;
use App\Models\PlatformAiAgent;
use App\Models\SeoArticle;
use App\Models\SeoSearchMetric;
use App\Models\SeoUrlInspection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class WatikSearchConsole
{
    public function __construct(private GoogleSearchConsole $google) {}

    public function sync(): array
    {
        if (! $this->google->ready()) {
            return ['connected' => false, 'reason' => 'credential_missing'];
        }

        $this->google->verifyAccess();
        $this->google->submitSitemap();
        $metrics = $this->syncMetrics();
        $inspections = $this->syncInspections();
        $summary = $this->summarize($metrics, $inspections);
        $this->report($summary);

        return ['connected' => true] + $summary;
    }

    private function syncMetrics(): int
    {
        $end = CarbonImmutable::now('America/Los_Angeles')->subDays(2)->toDateString();
        $start = CarbonImmutable::parse($end)->subDays(27)->toDateString();
        $articles = SeoArticle::where('status', 'published')->get()->keyBy(fn ($article) => route('articles.show', $article->slug));
        $saved = 0;

        for ($offset = 0; $offset <= 25000; $offset += 25000) {
            $rows = collect($this->google->searchAnalytics($start, $end, $offset)['rows'] ?? []);
            foreach ($rows as $row) {
                [$date, $page, $query] = array_pad($row['keys'] ?? [], 3, '');
                if (! $date || ! $page) {
                    continue;
                }
                SeoSearchMetric::updateOrCreate(['row_key' => hash('sha256', $date."\0".$page."\0".$query)], [
                    'seo_article_id' => $articles->get($page)?->id,
                    'metric_date' => $date,
                    'page' => $page,
                    'query' => $query,
                    'clicks' => (float) ($row['clicks'] ?? 0),
                    'impressions' => (float) ($row['impressions'] ?? 0),
                    'ctr' => (float) ($row['ctr'] ?? 0),
                    'position' => (float) ($row['position'] ?? 0),
                ]);
                $saved++;
            }
            if ($rows->count() < 25000) {
                break;
            }
        }

        return $saved;
    }

    private function syncInspections(): int
    {
        $articles = SeoArticle::where('status', 'published')->latest('published_at')->get()
            ->sortBy(function ($article) {
                $last = $article->urlInspections()->max('inspected_at');

                return $last ? CarbonImmutable::parse($last)->timestamp : 0;
            })
            ->take(10);
        $saved = 0;
        foreach ($articles as $article) {
            $result = $this->google->inspect(route('articles.show', $article->slug));
            $index = data_get($result, 'inspectionResult.indexStatusResult', []);
            SeoUrlInspection::create([
                'seo_article_id' => $article->id,
                'inspected_at' => now(),
                'verdict' => $index['verdict'] ?? null,
                'coverage_state' => $index['coverageState'] ?? null,
                'indexing_state' => $index['indexingState'] ?? null,
                'page_fetch_state' => $index['pageFetchState'] ?? null,
                'last_crawl_at' => $index['lastCrawlTime'] ?? null,
                'google_canonical' => $index['googleCanonical'] ?? null,
                'user_canonical' => $index['userCanonical'] ?? null,
                'referring_urls' => $index['referringUrls'] ?? [],
                'raw' => $result['inspectionResult'] ?? [],
            ]);
            $saved++;
        }

        return $saved;
    }

    private function summarize(int $metricRows, int $inspections): array
    {
        $from = now()->subDays(28)->toDateString();
        $metrics = SeoSearchMetric::where('metric_date', '>=', $from);
        $impressions = (float) (clone $metrics)->sum('impressions');
        $clicks = (float) (clone $metrics)->sum('clicks');
        $positionRows = (clone $metrics)->where('impressions', '>', 0)->get(['position', 'impressions']);
        $weightedPosition = $positionRows->sum(fn ($row) => $row->position * $row->impressions);
        $averagePosition = $impressions > 0 ? round($weightedPosition / $impressions, 1) : null;
        $indexed = SeoArticle::where('status', 'published')->get()->filter(function ($article) {
            return $article->urlInspections()->latest('inspected_at')->value('verdict') === 'PASS';
        })->count();
        $total = SeoArticle::where('status', 'published')->count();

        return [
            'metric_rows' => $metricRows,
            'inspections' => $inspections,
            'clicks' => round($clicks, 1),
            'impressions' => round($impressions, 1),
            'ctr' => $impressions > 0 ? round(($clicks / $impressions) * 100, 2) : 0,
            'position' => $averagePosition,
            'indexed' => $indexed,
            'articles' => $total,
        ];
    }

    private function report(array $summary): void
    {
        $agent = PlatformAiAgent::where('key', 'seo')->first();
        if (! $agent) {
            return;
        }
        $date = now('Asia/Jakarta')->toDateString();
        $title = 'Pantauan Google Search Console · '.$date;
        $position = $summary['position'] === null ? 'belum cukup data' : number_format($summary['position'], 1, ',', '.');
        $message = "Bos, sinkronisasi Search Console selesai. Dalam 28 hari: {$summary['clicks']} klik, {$summary['impressions']} impresi, CTR {$summary['ctr']}%, dan posisi rata-rata {$position}. Artikel terindeks {$summary['indexed']} dari {$summary['articles']}. Sitemap juga sudah kukirim ulang ke Google.";
        $task = $agent->tasks()->updateOrCreate(['type' => 'seo_monitor', 'title' => $title], [
            'summary' => $message,
            'recommendation' => 'Pantau halaman belum terindeks dan query dengan impresi tinggi tetapi CTR rendah.',
            'status' => 'completed', 'risk' => 'low', 'requires_approval' => false,
            'payload' => $summary + ['site' => $this->google->site(), 'sitemap' => $this->google->sitemap()],
            'result' => $summary, 'executed_at' => now(),
        ]);
        if ($task->wasRecentlyCreated) {
            $agent->messages()->create(['role' => 'assistant', 'content' => $message, 'meta' => ['mode' => 'internal', 'proactive' => true, 'task_id' => $task->id]]);
        }
        PlatformActivityLog::record('seo.search_console.sync', 'Watik menyinkronkan Google Search Console.', $task, metadata: $summary);
    }
}
