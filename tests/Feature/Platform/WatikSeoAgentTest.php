<?php

namespace Tests\Feature\Platform;

use App\Models\PlatformAiAgent;
use App\Models\PlatformAiTask;
use App\Models\SeoArticle;
use App\Services\PlatformAgents\Seo\WatikWriter;
use App\Services\PlatformAiOperations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WatikSeoAgentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('platform_ai_agents', function (Blueprint $table) {
            $table->id(); $table->string('key')->unique(); $table->string('name'); $table->string('department'); $table->text('mission');
            $table->string('status')->default('active'); $table->string('autonomy'); $table->unsignedInteger('daily_budget')->default(0);
            $table->json('permissions')->nullable(); $table->json('settings')->nullable(); $table->timestamp('last_run_at')->nullable(); $table->timestamp('next_run_at')->nullable(); $table->timestamps();
        });
        Schema::create('platform_ai_tasks', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('platform_ai_agent_id'); $table->string('type'); $table->string('title'); $table->text('summary');
            $table->text('recommendation')->nullable(); $table->string('status'); $table->string('risk'); $table->boolean('requires_approval');
            $table->json('payload')->nullable(); $table->timestamp('executed_at')->nullable(); $table->timestamps();
        });
        Schema::create('platform_ai_messages', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('platform_ai_agent_id'); $table->string('role'); $table->longText('content'); $table->json('meta')->nullable(); $table->timestamps();
        });
        Schema::create('platform_activity_logs', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('platform_admin_id')->nullable(); $table->unsignedBigInteger('business_id')->nullable(); $table->string('action');
            $table->string('subject_type')->nullable(); $table->unsignedBigInteger('subject_id')->nullable(); $table->text('description'); $table->json('metadata')->nullable();
            $table->string('ip_address')->nullable(); $table->string('user_agent')->nullable(); $table->timestamps();
        });
        Schema::create('seo_articles', function (Blueprint $table) {
            $table->id(); $table->string('slug')->unique(); $table->string('title'); $table->text('description'); $table->string('keyword'); $table->string('category');
            $table->string('image'); $table->unsignedTinyInteger('minutes'); $table->text('intro'); $table->json('sections'); $table->json('faq'); $table->json('links')->nullable();
            $table->json('research_sources'); $table->string('topic_fingerprint')->unique(); $table->string('generation_slot')->unique(); $table->string('status');
            $table->unsignedBigInteger('platform_ai_agent_id')->nullable(); $table->timestamp('published_at')->nullable(); $table->timestamps();
        });
    }

    public function test_watik_is_a_full_ai_team_member(): void
    {
        $this->artisan('yoka:ensure-ai-team')->expectsOutputToContain('Watik')->assertSuccessful();

        $this->assertDatabaseHas('platform_ai_agents', [
            'key' => 'seo', 'name' => 'Watik', 'autonomy' => 'auto_internal', 'status' => 'active',
        ]);
        $this->assertSame('SEO Content Strategist', PlatformAiOperations::PROFILES['seo']['title']);
    }

    public function test_watik_creates_reviewable_draft_and_only_publishes_after_approval(): void
    {
        Storage::fake('public');
        config(['services.yoka_ai.key' => 'test', 'services.seo_writer.enabled' => true]);
        app(PlatformAiOperations::class)->ensureAgents();

        $article = [
            'title' => 'Cara Membuat SOP Kasir Cafe untuk Mengurangi Kesalahan',
            'slug' => 'cara-membuat-sop-kasir-cafe',
            'description' => 'Panduan membuat SOP kasir cafe yang rapi untuk mengurangi salah input, selisih kas, dan antrean pelanggan.',
            'keyword' => 'cara membuat SOP kasir cafe',
            'category' => 'Operasional',
            'intro' => 'SOP kasir membantu setiap orang menjalankan langkah yang sama.',
            'sections' => collect(range(1, 5))->map(fn ($i) => ['h' => "Bagian {$i}", 'p' => [str_repeat('Penjelasan praktis untuk pemilik usaha yang menjalankan operasional setiap hari. ', 20)]])->all(),
            'faq' => [['Apa itu SOP kasir?', 'Panduan kerja kasir.'], ['Siapa yang memakai?', 'Semua kasir.'], ['Kapan dievaluasi?', 'Setiap ada perubahan alur.']],
            'links' => [],
            'sources' => [
                ['title' => 'Sumber A', 'url' => 'https://example.com/a', 'publisher' => 'A'],
                ['title' => 'Sumber B', 'url' => 'https://example.com/b', 'publisher' => 'B'],
                ['title' => 'Sumber C', 'url' => 'https://example.com/c', 'publisher' => 'C'],
            ],
            'image_prompt' => 'Kasir cafe Indonesia sedang mengikuti SOP pembukaan shift.',
        ];
        Http::fakeSequence()
            ->push(['output_text' => 'Dossier riset SOP kasir cafe.', 'output' => [['content' => [['type' => 'output_text', 'text' => 'Dossier riset SOP kasir cafe.', 'annotations' => [
                ['type' => 'url_citation', 'url' => 'https://example.com/a'], ['type' => 'url_citation', 'url' => 'https://example.com/b'], ['type' => 'url_citation', 'url' => 'https://example.com/c'],
            ]]]]]], 200)
            ->push(['output_text' => json_encode($article, JSON_UNESCAPED_UNICODE), 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($article), 'annotations' => []]]]]], 200)
            ->push(['data' => [['b64_json' => base64_encode('fake-webp')]]], 200);

        $agent = PlatformAiAgent::where('key', 'seo')->firstOrFail();
        $task = PlatformAiTask::create([
            'platform_ai_agent_id' => $agent->id, 'type' => 'seo_article',
            'title' => 'Buat artikel SOP kasir cafe', 'summary' => 'Buat artikel lengkap dan gambar yang relevan.',
            'status' => 'approved', 'risk' => 'low', 'requires_approval' => true, 'payload' => [],
        ]);
        $first = app(WatikWriter::class)->draftForTask($task);
        $second = app(WatikWriter::class)->draftForTask($task);

        $this->assertNotNull($first);
        $this->assertTrue($first->is($second));
        $this->assertSame('draft', $first->status);
        $this->assertNull($first->published_at);
        $this->assertSame(1, SeoArticle::count());
        Storage::disk('public')->assertExists('articles/watik/cara-membuat-sop-kasir-cafe.webp');
        $this->get('/artikel/cara-membuat-sop-kasir-cafe')->assertNotFound();

        app(WatikWriter::class)->publishDraft($first);
        $this->get('/artikel/cara-membuat-sop-kasir-cafe')->assertOk()->assertSee('Sumber riset')->assertSee('Watik');
        Http::assertSentCount(3);
    }
}
