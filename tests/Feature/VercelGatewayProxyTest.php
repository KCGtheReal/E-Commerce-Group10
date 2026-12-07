<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VercelGatewayProxyTest extends TestCase
{
    use RefreshDatabase;

    public function test_trust_vercel_proxy_host_forces_allowlisted_vercel_root_url_without_leaking_into_subsequent_requests(): void
    {
        $proxied = $this->withHeaders([
            'X-Reset-Public-Host' => 'e-commerce-clothing-gray.vercel.app',
            'X-Reset-Public-Proto' => 'https',
        ])->get('/login');

        $proxied->assertOk()
            ->assertSee('https://e-commerce-clothing-gray.vercel.app/forgot-password', false);

        // Next request without X-Reset-Public-Host must revert cleanly to app default host
        $this->flushHeaders();
        $local = $this->get('/login');
        $local->assertOk()
            ->assertDontSee('https://e-commerce-clothing-gray.vercel.app/forgot-password', false);
    }

    public function test_trust_vercel_proxy_host_ignores_untrusted_host_headers(): void
    {
        $response = $this->withHeaders([
            'X-Reset-Public-Host' => 'evil.example.com',
            'X-Reset-Public-Proto' => 'https',
        ])->get('/login');

        $response->assertOk()
            ->assertDontSee('evil.example.com', false);
    }

    public function test_vercel_gateway_helpers_rewrite_redirect_and_cookie_headers_and_prioritize_active_tunnels(): void
    {
        if (! defined('RESET_PROXY_HELPERS_ONLY')) {
            define('RESET_PROXY_HELPERS_ONLY', true);
        }
        require_once base_path('api/index.php');

        $this->assertSame('https://demo.trycloudflare.com', reset_normalize_origin_url('  https://demo.trycloudflare.com/  '));
        $this->assertNull(reset_normalize_origin_url('ftp://demo.trycloudflare.com'));

        $tunnelOrigin = 'https://sample-tunnel.trycloudflare.com';
        $publicOrigin = 'https://e-commerce-clothing-gray.vercel.app';
        $publicHost = 'e-commerce-clothing-gray.vercel.app';

        $this->assertSame(
            'Location: https://e-commerce-clothing-gray.vercel.app/account/orders',
            reset_rewrite_proxy_header_line(
                'Location: https://sample-tunnel.trycloudflare.com/account/orders',
                $tunnelOrigin,
                $publicOrigin,
                $publicHost
            )
        );

        $this->assertSame(
            'Set-Cookie: reset-session=abc; Path=/; HttpOnly; SameSite=Lax',
            reset_rewrite_proxy_header_line(
                'Set-Cookie: reset-session=abc; Domain=sample-tunnel.trycloudflare.com; Path=/; HttpOnly; SameSite=Lax',
                $tunnelOrigin,
                $publicOrigin,
                $publicHost
            )
        );

        $this->assertNull(reset_rewrite_proxy_header_line('Transfer-Encoding: chunked', $tunnelOrigin, $publicOrigin, $publicHost));
        $this->assertTrue(reset_is_tunnel_error_response(530, 'Cloudflare Tunnel error 1033'));
        $this->assertFalse(reset_is_tunnel_error_response(200, 'OK'));

        $candidates = reset_resolve_backend_candidates(
            null,
            [
                'https://e-commerce-clothing-gray.vercel.app',
                'https://one.trycloudflare.com/',
                'https://reset-store-cambodia.loca.lt',
                'https://one.trycloudflare.com',
            ],
            10,
            'e-commerce-clothing-gray.vercel.app'
        );
        $this->assertSame(['https://one.trycloudflare.com', 'https://reset-store-cambodia.loca.lt'], $candidates);

        $pgParts = reset_extract_postgres_connection_parts('postgresql://postgres.demo:secret%24pass@aws-1-ap-southeast-1.pooler.supabase.com:6543/postgres');
        $this->assertSame([
            'host' => 'aws-1-ap-southeast-1.pooler.supabase.com',
            'port' => '6543',
            'database' => 'postgres',
            'username' => 'postgres.demo',
            'password' => 'secret$pass',
        ], $pgParts);
        $this->assertSame([], reset_extract_postgres_connection_parts('aws-1-ap-southeast-1.pooler.supabase.com'));
    }
}
