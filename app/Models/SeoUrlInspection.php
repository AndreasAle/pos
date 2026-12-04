<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoUrlInspection extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['inspected_at' => 'datetime', 'last_crawl_at' => 'datetime', 'referring_urls' => 'array', 'raw' => 'array'];
    }

    public function article()
    {
        return $this->belongsTo(SeoArticle::class, 'seo_article_id');
    }
}
