<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;

/**
 * Security headers on every web response, including a Content-Security-Policy with a nonce
 * for this request. Vite, @routes (Ziggy) and the React refresh script get the same nonce.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $nonce = Vite::useCspNonce();
        $response = $next($request);

        $h = $response->headers;
        $h->set('X-Frame-Options', 'DENY');
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if (app()->environment('production')) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        $h->set('Content-Security-Policy', $this->policy($nonce));

        return $response;
    }

    protected function policy(string $nonce): string
    {
        $script = ["'self'", "'nonce-$nonce'"];
        $style = ["'self'", "'unsafe-inline'"];
        $connect = ["'self'"];
        // Local development only: the Vite dev server and its hot-reload websocket.
        if (app()->environment('local')) {
            foreach ($this->devServers() as $origin) {
                $script[] = $origin;
                $style[] = $origin;
                $connect[] = $origin;
                $connect[] = preg_replace('#^http#', 'ws', $origin);
            }
        }

        return implode('; ', [
            "default-src 'self'",
            "img-src 'self' data: blob:",
            'style-src '.implode(' ', array_unique($style)),
            'script-src '.implode(' ', array_unique($script)),
            'connect-src '.implode(' ', array_unique($connect)),
            "font-src 'self' data:",
            "object-src 'none'",
            "frame-ancestors 'none'",
            "form-action 'self'",
            "base-uri 'self'",
        ]);
    }

    /** http://localhost:5173 plus the address Vite wrote to public/hot, if it is running. */
    protected function devServers(): array
    {
        $servers = ['http://localhost:5173', 'http://127.0.0.1:5173', 'http://[::1]:5173'];
        $hot = public_path('hot');
        if (is_file($hot) && ($url = trim((string) file_get_contents($hot))) && preg_match('#^https?://[^/\s]+$#', $url)) {
            $servers[] = $url;
        }

        return array_values(array_unique($servers));
    }
}
