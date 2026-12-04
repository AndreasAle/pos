<?php

namespace App\Services\PlatformAgents\Seo;

use App\Models\PlatformActivityLog;
use App\Models\PlatformAiAgent;
use App\Models\PlatformAiTask;
use App\Models\SeoArticle;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class WatikWriter
{
    public const DAILY_LIMIT = 2;

    public function draftForTask(PlatformAiTask $task): SeoArticle
    {
        if (! config('services.seo_writer.enabled') || ! filled(config('services.yoka_ai.key'))) {
            throw new RuntimeException('Watik belum terhubung ke layanan riset dan penulisan.');
        }

        $slot = 'draft-task-'.$task->id;

        return Cache::lock('watik-'.$slot, 600)->block(3, function () use ($task, $slot) {
            if ($existing = SeoArticle::where('generation_slot', $slot)->first()) {
                return $existing;
            }

            $agent = $task->agent ?: PlatformAiAgent::where('key', 'seo')->where('status', 'active')->first();
            if (! $agent || $agent->key !== 'seo' || $agent->status !== 'active') {
                throw new RuntimeException('Agen Watik sedang tidak aktif.');
            }

            $article = $this->researchAndWrite(trim($task->title."\n".$task->summary));
            $this->validate($article);
            $fingerprint = hash('sha256', Str::lower(trim($article['keyword'])));
            if (SeoArticle::where('topic_fingerprint', $fingerprint)->exists()) {
                throw new RuntimeException('Watik menolak topik atau keyword yang sudah pernah dibuat.');
            }

            $slug = $this->uniqueSlug($article['slug'] ?: $article['title']);

            return SeoArticle::create([
                'slug' => $slug, 'title' => $article['title'], 'description' => $article['description'],
                'keyword' => $article['keyword'], 'category' => $article['category'],
                'image' => $this->generateImage($article['image_prompt'], $slug),
                'minutes' => max(5, min(15, (int) ceil(str_word_count(strip_tags(json_encode($article['sections']))) / 200))),
                'intro' => $article['intro'], 'sections' => $article['sections'], 'faq' => $article['faq'],
                'links' => $article['links'] ?? [], 'research_sources' => $article['sources'],
                'topic_fingerprint' => $fingerprint, 'generation_slot' => $slot, 'status' => 'draft',
                'platform_ai_agent_id' => $agent->id, 'published_at' => null,
            ]);
        });
    }

    public function publishDraft(SeoArticle $article): SeoArticle
    {
        if ($article->status === 'published') {
            return $article;
        }
        if ($article->status !== 'draft') {
            throw new RuntimeException('Artikel ini bukan draf yang dapat diterbitkan.');
        }

        $article->update(['status' => 'published', 'published_at' => now()]);
        PlatformActivityLog::record('seo.article.publish', "Watik menerbitkan artikel {$article->title} setelah disetujui.", $article);
        try {
            app(GoogleSearchConsole::class)->submitSitemap();
        } catch (\Throwable $e) {
            Log::warning('Watik belum dapat mengirim sitemap setelah publikasi.', ['exception' => class_basename($e)]);
        }

        return $article->fresh();
    }

    /** @deprecated Publikasi langsung sengaja ditutup; semua artikel harus melewati draftForTask + publishDraft. */
    private function publish(string $slot): ?SeoArticle
    {
        if (! config('services.seo_writer.enabled') || ! filled(config('services.yoka_ai.key'))) {
            return null;
        }

        $slotKey = now('Asia/Jakarta')->format('Y-m-d').'-'.$slot;
        return Cache::lock('watik-publish-'.$slotKey, 600)->block(3, function () use ($slotKey) {
            if (SeoArticle::where('generation_slot', $slotKey)->exists()
                || SeoArticle::whereDate('published_at', now('Asia/Jakarta')->toDateString())->count() >= self::DAILY_LIMIT) {
                return null;
            }

            $agent = PlatformAiAgent::where('key', 'seo')->where('status', 'active')->first();
            if (! $agent) {
                return null;
            }

            $article = $this->researchAndWrite();
            $this->validate($article);
            $fingerprint = hash('sha256', Str::lower(trim($article['keyword'])));
            if (SeoArticle::where('topic_fingerprint', $fingerprint)->exists()) {
                throw new RuntimeException('Watik menolak topik duplikat.');
            }

            $slug = $this->uniqueSlug($article['slug'] ?: $article['title']);
            $image = $this->generateImage($article['image_prompt'], $slug);
            $published = SeoArticle::create([
                'slug' => $slug,
                'title' => $article['title'],
                'description' => $article['description'],
                'keyword' => $article['keyword'],
                'category' => $article['category'],
                'image' => $image,
                'minutes' => max(5, min(15, (int) ceil(str_word_count(strip_tags(json_encode($article['sections']))) / 200))),
                'intro' => $article['intro'],
                'sections' => $article['sections'],
                'faq' => $article['faq'],
                'links' => $article['links'] ?? [],
                'research_sources' => $article['sources'],
                'topic_fingerprint' => $fingerprint,
                'generation_slot' => $slotKey,
                'status' => 'published',
                'platform_ai_agent_id' => $agent->id,
                'published_at' => now(),
            ]);

            $agent->tasks()->create([
                'type' => 'seo_article',
                'title' => 'Artikel terbit · '.$published->title,
                'summary' => 'Watik meriset, menulis, membuat gambar, dan menerbitkan artikel SEO baru.',
                'recommendation' => 'Pantau impresi, posisi keyword, klik organik, dan konversi ke trial.',
                'status' => 'completed',
                'risk' => 'low',
                'requires_approval' => false,
                'payload' => ['article_id' => $published->id, 'slug' => $slug, 'sources' => $article['sources']],
                'executed_at' => now(),
            ]);
            $agent->messages()->create([
                'role' => 'assistant',
                'content' => "Bos, artikel baru sudah terbit: {$published->title}. Aku pakai keyword {$published->keyword}, riset dari ".count($article['sources']).' sumber, dan gambarnya kubuat khusus sesuai topik. Besok aku lanjut cari celah keyword lain supaya tidak saling makan trafik.',
                'meta' => ['mode' => 'ai', 'proactive' => true, 'article_id' => $published->id],
            ]);
            $agent->update(['last_run_at' => now(), 'next_run_at' => now()->addHours(12)]);
            PlatformActivityLog::record('seo.article.publish', "Watik menerbitkan artikel {$published->title}.", $published);
            try {
                app(GoogleSearchConsole::class)->submitSitemap();
            } catch (\Throwable $e) {
                Log::warning('Watik belum dapat mengirim sitemap setelah publikasi.', ['exception' => class_basename($e)]);
            }

            return $published;
        });
    }

    private function researchAndWrite(?string $requestedTopic = null): array
    {
        $existing = collect(\App\Http\Controllers\ArticleController::articles())->pluck('keyword')->join(', ');
        $client = fn () => Http::baseUrl(rtrim((string) config('services.yoka_ai.url'), '/'))
            ->withToken(config('services.yoka_ai.key'))->timeout(180)->retry(3, 2000);
        $research = $client()->post('/responses', [
            'model' => config('services.yoka_ai.deep_model') ?: config('services.yoka_ai.model'),
            'tools' => [['type' => 'web_search', 'search_context_size' => 'high']],
            'input' => [[
                'role' => 'system',
                'content' => [['type' => 'input_text', 'text' => 'Kamu peneliti SEO Yoka POS. Lakukan pencarian web nyata. Pilih satu long-tail keyword Indonesia yang relevan untuk pemilik cafe, restoran, toko, kasir, stok, HPP, QRIS, atau laporan usaha. Utamakan sumber primer dan resmi. Buat dossier riset lengkap dengan fakta, search intent, sudut pembahasan, dan sedikitnya tiga sumber. Semua fakta harus memiliki citation. Jangan menulis artikel dulu.']],
            ], [
                'role' => 'user',
                'content' => [['type' => 'input_text', 'text' => "Instruksi/topik dari Bos yang wajib menjadi arah utama: ".($requestedTopic ?: 'Pilih peluang terbaik berdasarkan riset')."\n\nKeyword yang sudah ada dan tidak boleh diulang: {$existing}."]],
            ]],
            'max_output_tokens' => 5000,
        ])->throw()->json();

        $dossier = $this->outputText($research);
        $citedUrls = $this->citedUrls($research);
        if (! $dossier || count($citedUrls) < 3) {
            throw new RuntimeException('Riset web Watik tidak menghasilkan sedikitnya tiga sumber tercatat.');
        }
        $allowedSources = collect($citedUrls)->map(fn ($url) => '- '.$url)->join("\n");
        $response = $client()->post('/responses', [
            'model' => config('services.yoka_ai.deep_model') ?: config('services.yoka_ai.model'),
            'input' => [[
                'role' => 'system',
                'content' => [['type' => 'input_text', 'text' => 'Kamu Watik, editor SEO Yoka POS. Ubah dossier menjadi artikel Bahasa Indonesia yang natural, tajam, dan praktis. Jangan membuat klaim di luar dossier. Sources hanya boleh memakai URL persis dari daftar sumber yang diizinkan.']],
            ], [
                'role' => 'user',
                'content' => [['type' => 'input_text', 'text' => "DOSSIER RISET:\n{$dossier}\n\nSUMBER YANG DIIZINKAN:\n{$allowedSources}\n\nBuat artikel mendalam 1.200-1.800 kata mengikuti schema. Setiap section wajib berisi sedikitnya 3 paragraf substantif. FAQ minimal 3. Image prompt harus relevan, fotorealistis, tanpa teks/logo/watermark."]],
            ]],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'watik_seo_article', 'strict' => true, 'schema' => $this->articleSchema()]],
            'max_output_tokens' => 12000,
        ])->throw()->json();

        $text = $this->outputText($response);
        $decoded = is_string($text) ? json_decode(trim(Str::of($text)->replaceMatches('/^```json|```$/m', '')), true) : null;
        if (! is_array($decoded)) {
            throw new RuntimeException('Watik menerima draf artikel yang tidak valid.');
        }
        $decoded['links'] = [];
        $decoded['faq'] = collect($decoded['faq'] ?? [])->map(fn ($faq) => array_is_list($faq)
            ? $faq
            : [(string) ($faq['question'] ?? ''), (string) ($faq['answer'] ?? '')])->all();
        $decoded['_cited_urls'] = $citedUrls;

        return $decoded;
    }

    private function outputText(array $response): ?string
    {
        $text = data_get($response, 'output_text');
        if (is_string($text) && $text !== '') {
            return $text;
        }
        $content = collect(data_get($response, 'output', []))->flatMap(fn ($item) => data_get($item, 'content', []))
            ->first(fn ($item) => ($item['type'] ?? null) === 'output_text');

        return is_array($content) && is_string($content['text'] ?? null) ? $content['text'] : null;
    }

    private function citedUrls(array $response): array
    {
        return collect(data_get($response, 'output', []))
            ->flatMap(fn ($item) => data_get($item, 'content', []))
            ->flatMap(fn ($content) => data_get($content, 'annotations', []))
            ->filter(fn ($annotation) => ($annotation['type'] ?? null) === 'url_citation')
            ->map(fn ($annotation) => $annotation['url'] ?? data_get($annotation, 'url_citation.url'))
            ->filter()->unique()->values()->all();
    }

    private function legacyResearchAndWrite(): array
    {
        $existing = collect(\App\Http\Controllers\ArticleController::articles())->pluck('keyword')->join(', ');
        $response = Http::baseUrl(rtrim((string) config('services.yoka_ai.url'), '/'))
            ->withToken(config('services.yoka_ai.key'))->timeout(120)->retry(3, 2000)->post('/responses', [
                'model' => config('services.yoka_ai.deep_model') ?: config('services.yoka_ai.model'),
                'tools' => [['type' => 'web_search', 'search_context_size' => 'high']],
                'input' => [[
                    'role' => 'system',
                    'content' => [['type' => 'input_text', 'text' => 'Kamu Watik, SEO Content Strategist Yoka POS. Riset web secara nyata sebelum menulis. Pilih long-tail keyword Indonesia dengan search intent informasional/komersial yang relevan untuk pemilik cafe, restoran, toko, kasir, stok, HPP, QRIS, atau laporan usaha. Utamakan sumber primer, resmi, dan kredibel. Jangan membuat statistik, kutipan, fitur Yoka, harga, atau klaim hukum yang tidak ada di sumber. Tulis Bahasa Indonesia natural, tajam, praktis, bukan bahasa AI. Balas hanya JSON valid.']],
                ], [
                    'role' => 'user',
                    'content' => [['type' => 'input_text', 'text' => "Keyword yang sudah ada dan tidak boleh diulang: {$existing}. Buat satu artikel mendalam 1.200-1.800 kata. Ikuti schema JSON yang diberikan: sections minimal 5; tiap section wajib berisi sedikitnya 3 paragraf substantif, h, list, dan ol. Jangan memadatkan pembahasan. FAQ minimal 3 objek question dan answer. Sources minimal 3 objek title, url, dan publisher; setiap URL wajib benar-benar berasal dari hasil web search dan memiliki citation. Image prompt harus menggambarkan situasi usaha Indonesia yang relevan, fotorealistis, tanpa teks/logo/watermark."]],
                ]],
                'text' => ['format' => [
                    'type' => 'json_schema', 'name' => 'watik_seo_article', 'strict' => true,
                    'schema' => $this->articleSchema(),
                ]],
                'max_output_tokens' => 12000,
                'temperature' => 0.3,
            ])->throw()->json();

        $text = data_get($response, 'output_text');
        if (! is_string($text)) {
            $text = collect(data_get($response, 'output', []))->flatMap(fn ($item) => data_get($item, 'content', []))
                ->firstWhere('type', 'output_text')['text'] ?? null;
        }
        $decoded = is_string($text) ? json_decode(trim(Str::of($text)->replaceMatches('/^```json|```$/m', '')), true) : null;
        if (! is_array($decoded)) {
            $status = data_get($response, 'status', 'unknown');
            $reason = data_get($response, 'incomplete_details.reason', 'unknown');
            throw new RuntimeException("Watik menerima hasil riset yang tidak valid (status: {$status}, alasan: {$reason}).");
        }
        $decoded['links'] = [];
        $decoded['faq'] = collect($decoded['faq'] ?? [])->map(fn ($faq) => array_is_list($faq)
            ? $faq
            : [(string) ($faq['question'] ?? ''), (string) ($faq['answer'] ?? '')])->all();
        $decoded['_cited_urls'] = collect(data_get($response, 'output', []))
            ->flatMap(fn ($item) => data_get($item, 'content', []))
            ->flatMap(fn ($content) => data_get($content, 'annotations', []))
            ->filter(fn ($annotation) => ($annotation['type'] ?? null) === 'url_citation')
            ->map(fn ($annotation) => $annotation['url'] ?? data_get($annotation, 'url_citation.url'))
            ->filter()->unique()->values()->all();

        return $decoded;
    }

    private function articleSchema(): array
    {
        return [
            'type' => 'object', 'additionalProperties' => false,
            'required' => ['title', 'slug', 'description', 'keyword', 'category', 'intro', 'sections', 'faq', 'sources', 'image_prompt'],
            'properties' => [
                'title' => ['type' => 'string'], 'slug' => ['type' => 'string'],
                'description' => ['type' => 'string', 'maxLength' => 155], 'keyword' => ['type' => 'string'],
                'category' => ['type' => 'string', 'enum' => ['Keuangan', 'Operasional']],
                'intro' => ['type' => 'string'], 'image_prompt' => ['type' => 'string'],
                'sections' => ['type' => 'array', 'minItems' => 5, 'items' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'required' => ['h', 'p', 'list', 'ol'],
                    'properties' => [
                        'h' => ['type' => 'string'],
                        'p' => ['type' => 'array', 'minItems' => 3, 'items' => ['type' => 'string', 'minLength' => 550]],
                        'list' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'ol' => ['type' => 'boolean'],
                    ],
                ]],
                'faq' => ['type' => 'array', 'minItems' => 3, 'items' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'required' => ['question', 'answer'],
                    'properties' => ['question' => ['type' => 'string'], 'answer' => ['type' => 'string']],
                ]],
                'sources' => ['type' => 'array', 'minItems' => 3, 'items' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'required' => ['title', 'url', 'publisher'],
                    'properties' => ['title' => ['type' => 'string'], 'url' => ['type' => 'string'], 'publisher' => ['type' => 'string']],
                ]],
            ],
        ];
    }

    private function validate(array $article): void
    {
        foreach (['title', 'description', 'keyword', 'category', 'intro', 'sections', 'faq', 'sources', 'image_prompt'] as $field) {
            if (blank($article[$field] ?? null)) {
                throw new RuntimeException("Artikel Watik tidak punya {$field}.");
            }
        }
        if (count($article['sections']) < 5 || count($article['faq']) < 3 || count($article['sources']) < 3) {
            throw new RuntimeException('Artikel Watik belum memenuhi kedalaman minimum.');
        }
        $words = str_word_count(strip_tags(collect($article['sections'])->flatMap(fn ($section) => $section['p'] ?? [])->join(' ')));
        if ($words < 900) {
            throw new RuntimeException('Artikel Watik terlalu dangkal untuk diterbitkan.');
        }
        $cited = collect($article['_cited_urls'] ?? []);
        foreach ($article['sources'] as $source) {
            if (! filter_var($source['url'] ?? null, FILTER_VALIDATE_URL) || ! $cited->contains($source['url'])) {
                throw new RuntimeException('Sumber riset Watik tidak valid.');
            }
        }
        if (mb_strlen($article['description']) > 160 || ! in_array($article['category'], ['Keuangan', 'Operasional'], true)) {
            throw new RuntimeException('Metadata SEO Watik tidak valid.');
        }
    }

    private function generateImage(string $prompt, string $slug): string
    {
        $response = Http::baseUrl(rtrim((string) config('services.yoka_ai.url'), '/'))
            ->withToken(config('services.yoka_ai.key'))->timeout(180)->post('/images/generations', [
                'model' => config('services.seo_writer.image_model'),
                'prompt' => $prompt.' Editorial website hero photo, landscape 3:2, Indonesian small business context, natural lighting, no text, no logos, no watermark.',
                'size' => '1536x1024', 'quality' => 'medium', 'output_format' => 'webp',
            ])->throw()->json();
        $encoded = data_get($response, 'data.0.b64_json');
        if (! is_string($encoded) || ($bytes = base64_decode($encoded, true)) === false) {
            throw new RuntimeException('Gambar artikel Watik gagal dibuat.');
        }
        $path = 'articles/watik/'.$slug.'.webp';
        Storage::disk('public')->put($path, $bytes);

        return 'storage/'.$path;
    }

    private function uniqueSlug(string $value): string
    {
        $base = Str::slug($value);
        $slug = $base;
        for ($i = 2; SeoArticle::where('slug', $slug)->exists() || array_key_exists($slug, \App\Http\Controllers\ArticleController::articles(false)); $i++) {
            $slug = $base.'-'.$i;
        }
        return $slug;
    }
}
