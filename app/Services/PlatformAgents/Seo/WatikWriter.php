<?php

namespace App\Services\PlatformAgents\Seo;

use App\Models\PlatformActivityLog;
use App\Models\PlatformAiAgent;
use App\Models\PlatformAiRun;
use App\Models\PlatformAiTask;
use App\Models\SeoArticle;
use App\Services\PlatformAiTelemetry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class WatikWriter
{
    /** Batas keras panggilan API berbayar Watik per hari (normalnya dua per artikel: riset lalu tulis). */
    public const DAILY_CALL_LIMIT = 6;

    /** Jadwal otomatis berhenti dulu bila draf sebanyak ini belum direview. */
    public const MAX_PENDING_DRAFTS = 3;

    private const WEB_SEARCH_COST_USD = 0.01;

    public function __construct(private PlatformAiTelemetry $telemetry, private ArticleImage $images) {}

    public static function ready(): bool
    {
        return config('services.seo_writer.enabled') && filled(config('services.yoka_ai.key'));
    }

    public static function pendingDrafts(): int
    {
        return PlatformAiTask::where('type', 'seo_article')->where('status', 'approved')->whereNotNull('executed_at')->count();
    }

    public function draftForTask(PlatformAiTask $task): SeoArticle
    {
        if (! self::ready()) {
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

            // Hasil tiap tahap berbayar disimpan, supaya percobaan ulang tidak membayar tahap yang sudah jadi.
            $researchKey = "watik-research:{$task->id}";
            $articleKey = "watik-article:{$task->id}";

            $research = Cache::get($researchKey);
            if (! $research) {
                $research = $this->research($agent, $task);
                Cache::put($researchKey, $research, now()->addDays(7));
            }
            if ($research['keyword'] && $this->keywordTaken($research['keyword'])) {
                Cache::forget($researchKey);
                throw new RuntimeException('Keyword hasil riset sudah pernah dipakai, jadi artikelnya tidak kutulis.');
            }

            $article = Cache::get($articleKey);
            if (! $article) {
                $article = $this->write($agent, $task, $research);
                $this->validate($article);
                Cache::put($articleKey, $article, now()->addDays(7));
            }
            if ($this->keywordTaken($article['keyword'])) {
                Cache::forget($researchKey);
                Cache::forget($articleKey);
                throw new RuntimeException('Watik menolak topik atau keyword yang sudah pernah dibuat.');
            }

            $slug = $this->uniqueSlug($article['slug'] ?: $article['title']);
            $image = $this->images->pick($article['image_query'], $slug, $article['category']);
            $draft = SeoArticle::create([
                'slug' => $slug, 'title' => $article['title'], 'description' => $article['description'],
                'keyword' => $article['keyword'], 'category' => $article['category'],
                'image' => $image['path'], 'image_credit' => $image['credit'],
                'minutes' => max(5, min(15, (int) ceil(str_word_count(strip_tags(json_encode($article['sections']))) / 200))),
                'intro' => $article['intro'], 'sections' => $article['sections'], 'faq' => $article['faq'],
                'links' => [], 'research_sources' => $article['sources'],
                'topic_fingerprint' => $this->fingerprint($article['keyword']), 'generation_slot' => $slot, 'status' => 'draft',
                'platform_ai_agent_id' => $agent->id, 'published_at' => null,
            ]);
            Cache::forget($researchKey);
            Cache::forget($articleKey);

            return $draft;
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

    /** @return array{dossier: string, keyword: ?string, sources: array<int, array{url: string, title: string}>} */
    private function research(PlatformAiAgent $agent, PlatformAiTask $task): array
    {
        $existing = collect(\App\Http\Controllers\ArticleController::articles())->pluck('keyword')
            ->merge(SeoArticle::where('status', 'draft')->pluck('keyword'))->unique()->join(', ');
        $topic = trim($task->title."\n".$task->summary);
        $response = $this->call($agent, $task, 'seo.research', [
            'tools' => [['type' => 'web_search', 'search_context_size' => config('services.seo_writer.search_context')]],
            'input' => [
                $this->message('system', 'Kamu peneliti SEO Yoka POS. Lakukan pencarian web nyata, secukupnya. Pilih satu long-tail keyword Indonesia yang relevan untuk pemilik cafe, restoran, toko, kasir, stok, HPP, QRIS, atau laporan usaha. Utamakan sumber primer dan resmi. Buat dossier riset ringkas dengan fakta, search intent, sudut pembahasan, dan sedikitnya tiga sumber. Semua fakta harus memiliki citation. Jangan menulis artikel dulu. Baris pertama jawaban wajib berformat "KEYWORD: <keyword terpilih>".'),
                $this->message('user', "Instruksi/topik dari Bos yang wajib menjadi arah utama: {$topic}\n\nKeyword yang sudah ada dan tidak boleh diulang: {$existing}."),
            ],
            'max_output_tokens' => 5000,
        ]);

        $dossier = $this->outputText($response);
        $sources = $this->citedSources($response);
        if (! $dossier || count($sources) < 3) {
            throw new RuntimeException('Riset web Watik tidak menghasilkan sedikitnya tiga sumber tercatat.');
        }
        $keyword = preg_match('/^\W*KEYWORD\W*:\W*(.+?)[\s*"`.]*$/miu', $dossier, $match) ? mb_substr(trim($match[1]), 0, 200) : null;

        return compact('dossier', 'keyword', 'sources');
    }

    private function write(PlatformAiAgent $agent, PlatformAiTask $task, array $research): array
    {
        $allowed = collect($research['sources'])->map(fn ($source) => '- '.$source['url'])->join("\n");
        $response = $this->call($agent, $task, 'seo.write', [
            'input' => [
                $this->message('system', 'Kamu Watik, editor SEO Yoka POS. Ubah dossier menjadi artikel Bahasa Indonesia yang natural, tajam, dan praktis. Jangan membuat klaim di luar dossier. Sources hanya boleh memakai URL persis dari daftar sumber yang diizinkan.'),
                $this->message('user', "DOSSIER RISET:\n{$research['dossier']}\n\nSUMBER YANG DIIZINKAN:\n{$allowed}\n\nBuat artikel mendalam 1.200-1.800 kata mengikuti schema. Setiap section wajib berisi sedikitnya 3 paragraf substantif. FAQ minimal 3. image_query adalah 2-4 kata Bahasa Inggris untuk mencari foto stok yang cocok, misalnya \"coffee shop cashier\", tanpa nama merek."),
            ],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'watik_seo_article', 'strict' => true, 'schema' => $this->articleSchema()]],
            'max_output_tokens' => 12000,
        ]);

        $article = json_decode((string) $this->outputText($response), true);
        if (! is_array($article)) {
            throw new RuntimeException('Watik menerima draf artikel yang tidak valid.');
        }
        $article['keyword'] = $research['keyword'] ?: ($article['keyword'] ?? '');
        $article['faq'] = collect($article['faq'] ?? [])->map(fn ($faq) => array_is_list($faq)
            ? $faq
            : [(string) ($faq['question'] ?? ''), (string) ($faq['answer'] ?? '')])->all();
        // Kekurangan kecil dirapikan di kode, bukan dengan membuang artikel yang sudah dibayar.
        $article['description'] = Str::limit(trim((string) ($article['description'] ?? '')), 155, '', true);
        $article['sources'] = $this->citedOnly($article['sources'] ?? [], $research['sources']);

        return $article;
    }

    /** Satu-satunya pintu panggilan berbayar Watik: dicek batasnya, dicatat biayanya, tanpa retry otomatis. */
    private function call(PlatformAiAgent $agent, PlatformAiTask $task, string $operation, array $body): array
    {
        if ($this->telemetry->dailyBudgetReached()) {
            throw new RuntimeException('Batas biaya AI harian sudah tercapai.');
        }
        if (PlatformAiRun::where('operation', 'like', 'seo.%')->where('created_at', '>=', today())->count() >= self::DAILY_CALL_LIMIT) {
            throw new RuntimeException('Batas panggilan AI harian Watik sudah tercapai.');
        }

        $model = config('services.seo_writer.model') ?: config('services.yoka_ai.model');
        $started = microtime(true);
        try {
            $response = Http::baseUrl(rtrim((string) config('services.yoka_ai.url'), '/'))
                ->withToken(config('services.yoka_ai.key'))->timeout(150)
                ->post('/responses', ['model' => $model] + $body)->throw()->json() ?? [];
        } catch (\Throwable $e) {
            $this->telemetry->record($agent, $operation, $model, $started, [], $e, ['task_id' => $task->id]);
            throw $e;
        }
        $searches = collect($response['output'] ?? [])->where('type', 'web_search_call')->count();
        $this->telemetry->record($agent, $operation, $model, $started, $response, null, [
            'task_id' => $task->id, 'extra_cost_usd' => $searches * self::WEB_SEARCH_COST_USD,
        ]);

        return $response;
    }

    private function message(string $role, string $text): array
    {
        return ['role' => $role, 'content' => [['type' => 'input_text', 'text' => $text]]];
    }

    private function fingerprint(string $keyword): string
    {
        return hash('sha256', Str::lower(trim($keyword)));
    }

    private function keywordTaken(string $keyword): bool
    {
        return SeoArticle::where('topic_fingerprint', $this->fingerprint($keyword))->exists();
    }

    /** Buang sumber yang tidak pernah disitasi; lengkapi dari hasil riset bila kurang dari tiga. */
    private function citedOnly(array $sources, array $cited): array
    {
        $normalize = fn ($url) => $this->normalizeUrl((string) $url);
        $byUrl = collect($cited)->keyBy(fn ($source) => $normalize($source['url']));
        $kept = collect($sources)->filter(fn ($source) => $byUrl->has($normalize($source['url'] ?? '')))
            ->map(fn ($source) => ['url' => $byUrl[$normalize($source['url'])]['url']] + $source)
            ->keyBy(fn ($source) => $normalize($source['url']));
        foreach ($byUrl as $key => $source) {
            if ($kept->count() >= 3) {
                break;
            }
            $kept[$key] ??= $source + ['publisher' => (string) parse_url($source['url'], PHP_URL_HOST)];
        }

        return $kept->values()->all();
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

    private function citedSources(array $response): array
    {
        return collect(data_get($response, 'output', []))
            ->flatMap(fn ($item) => data_get($item, 'content', []))
            ->flatMap(fn ($content) => data_get($content, 'annotations', []))
            ->filter(fn ($annotation) => ($annotation['type'] ?? null) === 'url_citation')
            ->map(fn ($annotation) => [
                'url' => (string) ($annotation['url'] ?? data_get($annotation, 'url_citation.url')),
                'title' => (string) (($annotation['title'] ?? null) ?: ($annotation['url'] ?? '')),
            ])
            ->filter(fn ($source) => preg_match('#^https?://#i', $source['url']) && filter_var($source['url'], FILTER_VALIDATE_URL))
            ->unique(fn ($source) => $this->normalizeUrl($source['url']))->values()->all();
    }

    /** Abaikan parameter pelacakan, fragmen, dan garis miring akhir saat membandingkan URL. */
    private function normalizeUrl(string $url): string
    {
        $url = preg_replace(['/#.*$/', '/(?<=[?&])utm_[^&]*&?/i'], '', $url);

        return Str::lower(rtrim($url, '?&/'));
    }

    private function articleSchema(): array
    {
        return [
            'type' => 'object', 'additionalProperties' => false,
            'required' => ['title', 'slug', 'description', 'keyword', 'category', 'intro', 'sections', 'faq', 'sources', 'image_query'],
            'properties' => [
                'title' => ['type' => 'string'], 'slug' => ['type' => 'string'],
                'description' => ['type' => 'string', 'maxLength' => 155], 'keyword' => ['type' => 'string'],
                'category' => ['type' => 'string', 'enum' => ['Keuangan', 'Operasional']],
                'intro' => ['type' => 'string'], 'image_query' => ['type' => 'string'],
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
        foreach (['title', 'description', 'keyword', 'category', 'intro', 'sections', 'faq', 'sources', 'image_query'] as $field) {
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
        if (mb_strlen($article['description']) > 160 || ! in_array($article['category'], ['Keuangan', 'Operasional'], true)) {
            throw new RuntimeException('Metadata SEO Watik tidak valid.');
        }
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
