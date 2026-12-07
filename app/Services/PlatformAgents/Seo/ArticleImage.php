<?php

namespace App\Services\PlatformAgents\Seo;

use App\Models\SeoArticle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** Gambar artikel tanpa biaya AI: foto berlisensi dari Pexels, cadangannya gambar Yoka sendiri. */
class ArticleImage
{
    private const FALLBACKS = [
        'Keuangan' => ['images/features/transaksi-kasir.webp', 'images/features/pembayaran-qris.webp', 'images/about/dashboard-tim.webp'],
        'Operasional' => ['images/features/stok-resep.webp', 'images/features/kitchen-display.webp', 'images/features/shift-karyawan.webp', 'images/about/barista.jpg'],
    ];

    private const EXTENSIONS = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    /** @return array{path: string, credit: ?array} */
    public function pick(string $query, string $slug, string $category): array
    {
        try {
            if ($photo = $this->fromPexels($query, $slug)) {
                return $photo;
            }
        } catch (\Throwable $e) {
            // Gambar tidak boleh menggagalkan artikel yang sudah dibayar.
            Log::warning('Foto Pexels untuk artikel Watik gagal diambil.', ['exception' => class_basename($e)]);
        }
        $pool = self::FALLBACKS[$category] ?? self::FALLBACKS['Operasional'];

        return ['path' => $pool[crc32($slug) % count($pool)], 'credit' => null];
    }

    private function fromPexels(string $query, string $slug): ?array
    {
        $key = config('services.seo_writer.pexels_key');
        if (! filled($key) || blank($query)) {
            return null;
        }
        $photos = Http::withHeaders(['Authorization' => $key])->timeout(15)
            ->get('https://api.pexels.com/v1/search', ['query' => mb_substr($query, 0, 80), 'orientation' => 'landscape', 'per_page' => 15])
            ->throw()->json('photos') ?? [];
        $used = SeoArticle::whereNotNull('image_credit')->get(['image_credit'])->pluck('image_credit.photo_id')->all();
        $photo = collect($photos)->first(fn ($photo) => ! in_array($photo['id'] ?? null, $used, true));
        $url = (string) data_get($photo, 'src.landscape');
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'images.pexels.com') {
            return null;
        }

        $bytes = Http::timeout(20)->get($url)->throw()->body();
        $extension = self::EXTENSIONS[@getimagesizefromstring($bytes)[2] ?? 0] ?? null;
        if (! $extension) {
            return null;
        }
        $path = "articles/watik/{$slug}.{$extension}";
        if (! Storage::disk('public')->put($path, $bytes)) {
            return null;
        }
        $page = (string) ($photo['url'] ?? '');

        return ['path' => 'storage/'.$path, 'credit' => [
            'photo_id' => $photo['id'],
            'photographer' => (string) ($photo['photographer'] ?? 'Pexels'),
            'url' => str_starts_with($page, 'https://www.pexels.com/') ? $page : 'https://www.pexels.com',
        ]];
    }
}
