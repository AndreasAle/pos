<?php

namespace Tests\Feature\Platform;

use App\Jobs\PublishWatikArticle;
use App\Models\PlatformAiAgent;
use App\Models\PlatformAiRun;
use App\Models\PlatformAiTask;
use App\Models\SeoArticle;
use App\Services\PlatformAgents\Seo\ArticleImage;
use App\Services\PlatformAgents\Seo\WatikWriter;
use App\Services\PlatformAiBudget;
use App\Services\PlatformAiOperations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WatikSeoAgentTest extends TestCase
{
    use RefreshDatabase;

    public function test_watik_is_a_full_ai_team_member(): void
    {
        $this->artisan('yoka:ensure-ai-team')->expectsOutputToContain('Watik')->assertSuccessful();

        $this->assertDatabaseHas('platform_ai_agents', [
            'key' => 'seo', 'name' => 'Watik', 'autonomy' => 'auto_internal', 'status' => 'active',
        ]);
        $this->assertSame('SEO Content Strategist', PlatformAiOperations::PROFILES['seo']['title']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Http::preventStrayRequests();
        // Sama seperti produksi: penghitung harian harus benar di cache database, bukan hanya array.
        config([
            'cache.default' => 'database', 'services.yoka_ai.key' => 'test', 'services.yoka_ai.url' => 'https://ai.test/v1',
            'services.yoka_ai.daily_cost_budget_usd' => 5, 'services.seo_writer.enabled' => true, 'services.seo_writer.pexels_key' => null,
        ]);
        app(PlatformAiOperations::class)->ensureAgents();
    }

    private function task(string $title = 'Buat artikel SOP kasir cafe'): PlatformAiTask
    {
        return PlatformAiAgent::where('key', 'seo')->firstOrFail()->tasks()->create([
            'type' => 'seo_article', 'title' => $title, 'summary' => 'Buat artikel lengkap.', 'status' => 'approved',
            'risk' => 'low', 'requires_approval' => true, 'payload' => [], 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function research(string $keyword = 'cara membuat SOP kasir cafe'): array
    {
        return ['output' => [['type' => 'web_search_call'], ['type' => 'message', 'content' => [[
            'type' => 'output_text', 'text' => "KEYWORD: {$keyword}\nDossier riset.",
            'annotations' => collect(['a', 'b', 'c'])->map(fn ($x) => ['type' => 'url_citation', 'title' => "Sumber {$x}", 'url' => "https://example.com/{$x}?utm_source=openai"])->all(),
        ]]]], 'usage' => ['input_tokens' => 10000, 'output_tokens' => 1000]];
    }

    private function article(array $overrides = []): array
    {
        $article = $overrides + [
            'title' => 'Cara Membuat SOP Kasir Cafe', 'slug' => 'cara-membuat-sop-kasir-cafe',
            'description' => str_repeat('Panduan membuat SOP kasir cafe. ', 10), // terlalu panjang: harus dirapikan
            'keyword' => 'sop kasir', 'category' => 'Operasional', 'intro' => 'SOP kasir membantu.',
            'sections' => collect(range(1, 5))->map(fn ($i) => ['h' => "Bagian {$i}", 'p' => [str_repeat('Penjelasan praktis untuk pemilik usaha yang menjalankan operasional setiap hari. ', 20)], 'list' => [], 'ol' => false])->all(),
            'faq' => array_fill(0, 3, ['question' => 'Apa itu SOP?', 'answer' => 'Panduan kerja.']),
            'sources' => [
                ['title' => 'A', 'url' => 'https://example.com/a/', 'publisher' => 'A'],
                ['title' => 'Karangan', 'url' => 'https://palsu.test/x', 'publisher' => 'X'],
            ],
            'image_query' => 'coffee shop cashier',
        ];

        return ['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($article), 'annotations' => []]]]], 'usage' => ['input_tokens' => 2000, 'output_tokens' => 4000]];
    }

    public function test_draft_is_repaired_costed_and_only_public_after_approval(): void
    {
        Http::fakeSequence('ai.test/*')->push($this->research())->push($this->article());
        $task = $this->task();

        app(PlatformAiOperations::class)->execute($task->id, $task->idempotency_key);

        $draft = SeoArticle::sole();
        $this->assertSame('draft', $draft->status);
        $this->assertSame('cara membuat SOP kasir cafe', $draft->keyword);
        $this->assertLessThanOrEqual(155, mb_strlen($draft->description));
        $this->assertCount(3, $draft->research_sources);
        $this->assertStringNotContainsString('palsu.test', json_encode($draft->research_sources));
        $this->assertFileExists(public_path($draft->image));
        $this->assertSame(2, PlatformAiRun::where('operation', 'like', 'seo.%')->count());
        // 12.000 token masuk + 5.000 keluar + satu web search.
        $expected = (12000 * config('services.yoka_ai.input_cost_per_million') + 5000 * config('services.yoka_ai.output_cost_per_million')) / 1e6 + 0.01;
        $this->assertEqualsWithDelta($expected, (float) PlatformAiRun::sum('estimated_cost_usd'), 0.0001);
        $this->get('/artikel/'.$draft->slug)->assertNotFound();

        app(WatikWriter::class)->publishDraft($draft);
        $this->get('/artikel/'.$draft->slug)->assertOk()->assertSee('Sumber riset');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/images/'));
    }

    public function test_failed_task_is_never_retried_by_the_minute_cron(): void
    {
        Http::fake(['ai.test/*' => Http::response(['error' => ['message' => 'You have no credits remaining.']], 429)]);
        $task = $this->task();
        $operations = app(PlatformAiOperations::class);
        $operations->execute($task->id, $task->idempotency_key);

        foreach (range(1, 10) as $minute) {
            $this->assertSame(0, $operations->recoverPendingExecutions());
        }

        Http::assertSentCount(1);
        $this->assertSame(1, $task->agent->messages()->count());
    }

    public function test_manual_retry_reuses_paid_research(): void
    {
        Http::fakeSequence('ai.test/*')->push($this->research())->push(['error' => 'x'], 500)->push($this->article());
        $task = $this->task();
        $operations = app(PlatformAiOperations::class);
        $operations->execute($task->id, $task->idempotency_key);
        $this->assertSame(0, SeoArticle::count());

        $task->update(['idempotency_key' => $key = (string) Str::uuid()]);
        $operations->execute($task->id, $key);

        $this->assertSame(1, SeoArticle::count());
        $this->assertSame(1, PlatformAiRun::where('operation', 'seo.research')->count());
    }

    public function test_duplicate_keyword_stops_before_writing(): void
    {
        Http::fakeSequence('ai.test/*')->push($this->research())->push($this->article())->push($this->research());
        app(WatikWriter::class)->draftForTask($this->task());

        try {
            app(WatikWriter::class)->draftForTask($this->task('Lagi'));
            $this->fail('Keyword dobel seharusnya ditolak.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sudah pernah dipakai', $e->getMessage());
        }
        Http::assertSentCount(3);
    }

    public function test_daily_call_and_cost_limits_stop_paid_calls(): void
    {
        Http::fake();
        $agent = PlatformAiAgent::where('key', 'seo')->firstOrFail();
        $run = PlatformAiRun::create(['platform_ai_agent_id' => $agent->id, 'operation' => 'chat', 'status' => 'completed', 'estimated_cost_usd' => 5]);
        $task = $this->task();
        app(PlatformAiOperations::class)->execute($task->id, $task->idempotency_key);
        $this->assertStringContainsString('Batas biaya', $task->fresh()->error);

        $run->delete();
        foreach (range(1, WatikWriter::DAILY_CALL_LIMIT) as $i) {
            PlatformAiRun::create(['platform_ai_agent_id' => $agent->id, 'operation' => 'seo.research', 'status' => 'failed']);
        }
        $task = $this->task();
        app(PlatformAiOperations::class)->execute($task->id, $task->idempotency_key);
        $this->assertStringContainsString('Batas panggilan', $task->fresh()->error);
        Http::assertNothingSent();
    }

    public function test_request_budget_counts_on_database_cache(): void
    {
        $this->assertSame([true, true, false, false], collect(range(1, 4))->map(fn () => PlatformAiBudget::take('uji', 2))->all());
    }

    public function test_schedule_pauses_while_three_drafts_wait_for_review(): void
    {
        Http::fake();
        foreach (range(1, 3) as $i) {
            $this->task()->update(['executed_at' => now()]);
        }
        PublishWatikArticle::dispatchSync('08:00');

        $this->assertSame(3, PlatformAiTask::count());
        Http::assertNothingSent();
    }

    public function test_pexels_photo_is_stored_with_credit_and_failure_falls_back(): void
    {
        config(['services.seo_writer.pexels_key' => 'pexels-test']);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        Http::fake([
            'ai.test/*' => Http::sequence()->push($this->research())->push($this->article()),
            'api.pexels.com/*' => Http::sequence()->push(['photos' => [['id' => 7, 'photographer' => 'Sari', 'url' => 'https://www.pexels.com/photo/7/', 'src' => ['landscape' => 'https://images.pexels.com/7.png']]]])->push([], 500),
            'images.pexels.com/*' => Http::response($png),
        ]);
        $draft = app(WatikWriter::class)->draftForTask($this->task());
        Storage::disk('public')->assertExists(Str::after($draft->image, 'storage/'));
        app(WatikWriter::class)->publishDraft($draft);
        $this->get('/artikel/'.$draft->slug)->assertOk()->assertSee('Sari di Pexels');

        $fallback = app(ArticleImage::class)->pick('cashier', 'artikel-lain', 'Keuangan');
        $this->assertNull($fallback['credit']);
        $this->assertFileExists(public_path($fallback['path']));
    }
}
