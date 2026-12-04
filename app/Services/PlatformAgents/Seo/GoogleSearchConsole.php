<?php

namespace App\Services\PlatformAgents\Seo;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleSearchConsole
{
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters';

    public function ready(): bool
    {
        return (bool) config('services.google_search_console.enabled')
            && is_file((string) config('services.google_search_console.credentials'));
    }

    public function site(): string
    {
        return (string) config('services.google_search_console.site', 'sc-domain:yokapos.com');
    }

    public function sitemap(): string
    {
        return (string) config('services.google_search_console.sitemap', 'https://yokapos.com/sitemap.xml');
    }

    public function verifyAccess(): array
    {
        return $this->request()->get('https://www.googleapis.com/webmasters/v3/sites')->throw()->json();
    }

    public function submitSitemap(): void
    {
        $site = rawurlencode($this->site());
        $sitemap = rawurlencode($this->sitemap());
        $this->request()->send('PUT', "https://www.googleapis.com/webmasters/v3/sites/{$site}/sitemaps/{$sitemap}")->throw();
    }

    public function searchAnalytics(string $startDate, string $endDate, int $startRow = 0): array
    {
        $site = rawurlencode($this->site());

        return $this->request()->post("https://www.googleapis.com/webmasters/v3/sites/{$site}/searchAnalytics/query", [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'dimensions' => ['date', 'page', 'query'],
            'type' => 'web',
            'dataState' => 'final',
            'rowLimit' => 25000,
            'startRow' => $startRow,
        ])->throw()->json();
    }

    public function inspect(string $url): array
    {
        return $this->request()->post('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
            'inspectionUrl' => $url,
            'siteUrl' => $this->site(),
            'languageCode' => 'id-ID',
        ])->throw()->json();
    }

    private function request(): PendingRequest
    {
        if (! $this->ready()) {
            throw new RuntimeException('Credential Google Search Console belum tersedia.');
        }

        return Http::withToken($this->accessToken())->acceptJson()->timeout(60)->retry(3, 1500);
    }

    private function accessToken(): string
    {
        $credentials = $this->credentials();
        $cacheKey = 'google-search-console-token-'.hash('sha256', (string) $credentials['client_email']);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($credentials) {
            $now = time();
            $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
            $claims = $this->base64Url(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => $credentials['token_uri'],
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_THROW_ON_ERROR));
            $unsigned = $header.'.'.$claims;
            if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Gagal menandatangani token Search Console.');
            }
            $assertion = $unsigned.'.'.$this->base64Url($signature);
            $response = Http::asForm()->timeout(30)->retry(2, 1000)->post($credentials['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ])->throw()->json();

            $token = $response['access_token'] ?? null;
            if (! is_string($token) || $token === '') {
                throw new RuntimeException('Google tidak mengembalikan access token Search Console.');
            }

            return $token;
        });
    }

    private function credentials(): array
    {
        $path = (string) config('services.google_search_console.credentials');
        $json = is_file($path) ? file_get_contents($path) : false;
        $credentials = is_string($json) ? json_decode($json, true) : null;
        foreach (['client_email', 'private_key', 'token_uri'] as $field) {
            if (! is_array($credentials) || ! is_string($credentials[$field] ?? null) || $credentials[$field] === '') {
                throw new RuntimeException("Credential Search Console tidak memiliki {$field}.");
            }
        }

        return $credentials;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
