<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_articles', fn (Blueprint $table) => $table->json('image_credit')->nullable()->after('image'));
    }

    public function down(): void
    {
        Schema::table('seo_articles', fn (Blueprint $table) => $table->dropColumn('image_credit'));
    }
};
