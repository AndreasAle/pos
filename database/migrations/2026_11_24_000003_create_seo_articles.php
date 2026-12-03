<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_articles', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title');
            $table->text('description');
            $table->string('keyword');
            $table->string('category', 60);
            $table->string('image');
            $table->unsignedTinyInteger('minutes');
            $table->text('intro');
            $table->json('sections');
            $table->json('faq');
            $table->json('links')->nullable();
            $table->json('research_sources');
            $table->string('topic_fingerprint', 64)->unique();
            $table->string('generation_slot', 30)->unique();
            $table->string('status')->default('published');
            $table->foreignId('platform_ai_agent_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->index(['status', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_articles');
    }
};
