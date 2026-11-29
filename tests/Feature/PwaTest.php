<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PwaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_service_worker_is_served_uncached_from_the_site_root(): void
    {
        $response = $this->get('/sw.js');

        $response->assertOk();
        $this->assertStringContainsString('application/javascript', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));
        $this->assertSame('/', $response->headers->get('Service-Worker-Allowed'));
        $this->assertStringNotContainsString('__VERSION__', $response->getContent());
        $this->assertStringContainsString('/offline.html', $response->getContent());
    }

    public function test_the_web_app_manifest_lists_icons_that_exist(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);

        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/company', $manifest['start_url']);
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
        }
        $sizes = array_column($manifest['icons'], 'sizes');
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);
        $this->assertFileExists(public_path('offline.html'));
    }

    public function test_pages_link_the_manifest_and_fit_under_the_status_bar(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('rel="manifest"', $html);
        $this->assertStringContainsString('viewport-fit=cover', $html);
        $this->assertStringContainsString('apple-mobile-web-app-status-bar-style', $html);
    }
}
