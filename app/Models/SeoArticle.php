<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoArticle extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'image_credit' => 'array',
            'sections' => 'array',
            'faq' => 'array',
            'links' => 'array',
            'research_sources' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function agent()
    {
        return $this->belongsTo(PlatformAiAgent::class, 'platform_ai_agent_id');
    }

    public function searchMetrics()
    {
        return $this->hasMany(SeoSearchMetric::class);
    }

    public function urlInspections()
    {
        return $this->hasMany(SeoUrlInspection::class);
    }
}
