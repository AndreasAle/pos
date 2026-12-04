<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_articles', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('seo_articles')->whereNull('published_at')->update(['published_at' => now()]);
        Schema::table('seo_articles', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable(false)->change();
        });
    }
};
