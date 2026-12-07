<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class PlatformAiBudget
{
    /**
     * Ambil satu jatah request hari ini. Kunci dibuat dulu dengan add(): pada cache database,
     * increment() atas kunci yang belum ada mengembalikan false sehingga batasnya tidak pernah aktif.
     */
    public static function take(string $name, int $limit): bool
    {
        $key = 'ai-budget:'.$name.':'.now()->format('Y-m-d');
        Cache::add($key, 0, now()->endOfDay());

        return (int) Cache::increment($key) <= $limit;
    }
}
