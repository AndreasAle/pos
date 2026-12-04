<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoSearchMetric extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['metric_date' => 'date', 'clicks' => 'float', 'impressions' => 'float', 'ctr' => 'float', 'position' => 'float'];
    }

    public function article()
    {
        return $this->belongsTo(SeoArticle::class, 'seo_article_id');
    }
}
