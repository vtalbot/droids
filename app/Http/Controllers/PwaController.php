<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the service worker from the site root so it controls every page.
 * Its version follows the built assets, so each deploy installs a fresh
 * worker, and it is sent uncached so browsers and Cloudflare pick that up.
 */
class PwaController extends Controller
{
    public function __invoke(): Response
    {
        $script = (string) file_get_contents(resource_path('pwa/sw.js'));
        $manifest = public_path('build/manifest.json');
        $version = substr(md5($script.(is_file($manifest) ? md5_file($manifest) : '')), 0, 12);

        return response(str_replace('__VERSION__', $version, $script), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Service-Worker-Allowed' => '/',
        ]);
    }
}
