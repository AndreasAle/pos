<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_search_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seo_article_id')->nullable()->constrained()->nullOnDelete();
            $table->date('metric_date');
            $table->text('page');
            $table->string('query', 500)->default('');
            $table->string('row_key', 64)->unique();
            $table->decimal('clicks', 12, 2)->default(0);
            $table->decimal('impressions', 12, 2)->default(0);
            $table->decimal('ctr', 10, 6)->default(0);
            $table->decimal('position', 10, 4)->default(0);
            $table->timestamps();
            $table->index(['metric_date', 'seo_article_id']);
        });

        Schema::create('seo_url_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seo_article_id')->constrained()->cascadeOnDelete();
            $table->timestamp('inspected_at');
            $table->string('verdict')->nullable();
            $table->string('coverage_state')->nullable();
            $table->string('indexing_state')->nullable();
            $table->string('page_fetch_state')->nullable();
            $table->timestamp('last_crawl_at')->nullable();
            $table->text('google_canonical')->nullable();
            $table->text('user_canonical')->nullable();
            $table->json('referring_urls')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();
            $table->index(['seo_article_id', 'inspected_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_url_inspections');
        Schema::dropIfExists('seo_search_metrics');
    }
};
