<?php

namespace Tests\Feature\Platform;

use App\Services\PlatformAgents\Seo\GoogleSearchConsole;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleSearchConsoleTest extends TestCase
{
    public function test_service_account_can_call_official_search_console_endpoints(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        $path = tempnam(sys_get_temp_dir(), 'watik-gsc-');
        file_put_contents($path, json_encode([
            'client_email' => 'watik-seo@example.iam.gserviceaccount.com',
            'private_key' => $privateKey,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR));
        config([
            'services.google_search_console.enabled' => true,
            'services.google_search_console.credentials' => $path,
            'services.google_search_console.site' => 'sc-domain:yokapos.com',
            'services.google_search_console.sitemap' => 'https://yokapos.com/sitemap.xml',
            'cache.default' => 'array',
        ]);
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://oauth2.googleapis.com/token') {
                return Http::response(['access_token' => 'token', 'expires_in' => 3600]);
            }
            if (str_contains($request->url(), 'searchAnalytics')) {
                return Http::response(['rows' => []]);
            }
            if (str_contains($request->url(), 'urlInspection')) {
                return Http::response(['inspectionResult' => ['indexStatusResult' => ['verdict' => 'PASS']]]);
            }

            return Http::response(['siteEntry' => []]);
        });

        $google = app(GoogleSearchConsole::class);
        $this->assertTrue($google->ready());
        $this->assertSame([], $google->verifyAccess()['siteEntry']);
        $google->submitSitemap();
        $this->assertSame([], $google->searchAnalytics('2026-11-01', '2026-11-30')['rows']);
        $this->assertSame('PASS', data_get($google->inspect('https://yokapos.com/artikel/test'), 'inspectionResult.indexStatusResult.verdict'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'sc-domain%3Ayokapos.com'));

        @unlink($path);
    }
}
