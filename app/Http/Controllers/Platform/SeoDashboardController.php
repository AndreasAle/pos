<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Jobs\SyncWatikSearchConsole;
use App\Models\SeoArticle;
use App\Models\SeoSearchMetric;
use App\Models\SeoUrlInspection;
use App\Services\PlatformAgents\Seo\GoogleSearchConsole;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class SeoDashboardController extends Controller
{
    public function index(Request $request, GoogleSearchConsole $google)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $range = in_array($request->integer('range'), [7, 28, 90], true) ? $request->integer('range') : 28;
        $end = CarbonImmutable::today('Asia/Jakarta');
        $start = $end->subDays($range - 1);
        $metrics = SeoSearchMetric::whereBetween('metric_date', [$start->toDateString(), $end->toDateString()])->get();
        $previous = SeoSearchMetric::whereBetween('metric_date', [
            $start->subDays($range)->toDateString(), $start->subDay()->toDateString(),
        ])->get();

        $summary = $this->summary($metrics);
        $previousSummary = $this->summary($previous);
        $summary['clicks_change'] = $this->change($summary['clicks'], $previousSummary['clicks']);
        $summary['impressions_change'] = $this->change($summary['impressions'], $previousSummary['impressions']);

        $byDate = $metrics->groupBy(fn ($row) => $row->metric_date->toDateString());
        $chart = collect(range(0, $range - 1))->map(function ($offset) use ($start, $byDate) {
            $date = $start->addDays($offset);
            $rows = $byDate->get($date->toDateString(), collect());

            return ['date' => $date, 'clicks' => (float) $rows->sum('clicks'), 'impressions' => (float) $rows->sum('impressions')];
        });

        $topQueries = $this->ranked($metrics->filter(fn ($row) => filled($row->query))->groupBy('query'), 'query');
        $topPages = $this->ranked($metrics->groupBy('page'), 'page');
        $articles = SeoArticle::where('status', 'published')->latest('published_at')->get()->map(function ($article) {
            $inspection = $article->urlInspections()->latest('inspected_at')->first();
            $metrics = $article->searchMetrics()->where('metric_date', '>=', now()->subDays(28)->toDateString())->get();
            $totals = $this->summary($metrics);
            $age = $article->published_at->diffInDays(now());
            $opportunity = match (true) {
                ! $inspection || $inspection->verdict !== 'PASS' => 'Menunggu indeks Google',
                $totals['impressions'] >= 20 && $totals['ctr'] < 2 => 'CTR rendah: uji judul dan deskripsi',
                $totals['position'] !== null && $totals['position'] >= 11 && $totals['position'] <= 40 => 'Dekat halaman pertama: perkuat isi dan internal link',
                $age >= 14 && $totals['impressions'] <= 0 => 'Belum mendapat impresi setelah 14 hari',
                default => null,
            };

            return compact('article', 'inspection', 'totals', 'opportunity');
        });
        $latestInspection = SeoUrlInspection::latest('inspected_at')->first();
        $referringUrls = SeoUrlInspection::latest('inspected_at')->get()->flatMap(fn ($row) => $row->referring_urls ?? [])->unique()->take(10);

        return view('platform.seo-dashboard', compact(
            'range', 'summary', 'chart', 'topQueries', 'topPages', 'articles', 'latestInspection', 'referringUrls', 'google'
        ));
    }

    public function sync(): RedirectResponse
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        SyncWatikSearchConsole::dispatch();

        return back()->with('success', 'Sinkronisasi Search Console dimasukkan ke antrean Watik.');
    }

    private function summary(Collection $rows): array
    {
        $clicks = (float) $rows->sum('clicks');
        $impressions = (float) $rows->sum('impressions');
        $weightedPosition = $rows->sum(fn ($row) => $row->position * $row->impressions);

        return [
            'clicks' => round($clicks, 1),
            'impressions' => round($impressions, 1),
            'ctr' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0,
            'position' => $impressions > 0 ? round($weightedPosition / $impressions, 1) : null,
        ];
    }

    private function ranked(Collection $groups, string $key): Collection
    {
        return $groups->map(function (Collection $rows, string $value) use ($key) {
            $summary = $this->summary($rows);

            return [$key => $value] + $summary;
        })->sortByDesc('impressions')->take(10)->values();
    }

    private function change(float $current, float $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null;
    }
}
