<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class TrustVercelProxyHost
{
    /**
     * Allowlisted public Vercel hostnames permitted to override generated URLs when
     * proxying via Vercel -> Cloudflare/localtunnel to the PC Laravel backend.
     *
     * @var array<int, string>
     */
    private const ALLOWED_PUBLIC_HOSTS = [
        'e-commerce-clothing-gray.vercel.app',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $rawPublicHost = strtolower(trim((string) $request->header('X-Reset-Public-Host', '')));
        if ($rawPublicHost === '' || ! in_array($rawPublicHost, self::ALLOWED_PUBLIC_HOSTS, true)) {
            return $next($request);
        }

        $scheme = strtolower(trim((string) $request->header('X-Reset-Public-Proto', 'https'))) === 'http'
            ? 'http'
            : 'https';

        URL::forceScheme($scheme);
        URL::forceRootUrl("{$scheme}://{$rawPublicHost}");

        try {
            return $next($request);
        } finally {
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }
    }
}
