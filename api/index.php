<?php

declare(strict_types=1);

/**
 * RESET E-Commerce - Vercel Serverless Gateway & High-Performance Fallback
 *
 * When the user runs 'run-presentation.bat' on their PC in Cambodia, all dynamic
 * requests are seamlessly proxied to the PC backend (via BACKEND_PC_URL or the
 * live tunnel_url published in Cloud Firestore `settings/runtime_endpoints`) so
 * cart, orders, customer accounts, and Bakong KHQR stay unified with the APK.
 *
 * If the PC backend is offline, requests immediately execute on Vercel's Edge
 * Serverless fallback without long timeouts.
 */
if (! function_exists('reset_normalize_origin_url')) {
    function reset_normalize_origin_url(?string $raw): ?string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }

        $parsed = parse_url($value);
        if (! is_array($parsed)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = trim((string) ($parsed['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $port = isset($parsed['port']) ? ':'.(int) $parsed['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }
}

if (! function_exists('reset_discover_firestore_tunnels')) {
    /**
     * Discover active tunnel URLs from public Cloud Firestore `settings/runtime_endpoints`.
     *
     * Never caches empty results across requests so newly-started PC tunnels or transient
     * cold-start DNS/TLS delays recover immediately on the next request.
     *
     * @return array<int, string>
     */
    function reset_discover_firestore_tunnels(int $cacheTtlSeconds = 25): array
    {
        $cacheFile = '/tmp/pc_runtime_endpoints.json';
        if (file_exists($cacheFile) && (time() - (int) @filemtime($cacheFile)) < $cacheTtlSeconds) {
            $cached = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($cached) && ! empty($cached['candidates']) && is_array($cached['candidates'])) {
                return array_values(array_filter(array_map('reset_normalize_origin_url', $cached['candidates'])));
            }
        }

        $firestoreUrl = 'https://firestore.googleapis.com/v1/projects/reset-store-ecommerce/databases/(default)/documents/settings/runtime_endpoints';
        $raw = false;
        $httpCode = 0;

        if (extension_loaded('curl')) {
            $ch = curl_init($firestoreUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 2500);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, 4000);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);

            $raw = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } elseif (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 3.5,
                    'header' => "Accept: application/json\r\n",
                ],
            ]);
            $raw = @file_get_contents($firestoreUrl, false, $ctx);
            if (is_string($raw) && $raw !== '') {
                $httpCode = 200;
            }
        }

        $candidates = [];
        if (is_string($raw) && $httpCode === 200) {
            $doc = json_decode($raw, true);
            $fields = $doc['fields']['value']['mapValue']['fields'] ?? [];
            if (is_array($fields)) {
                foreach (['tunnel_url', 'localtunnel_url'] as $fieldKey) {
                    $candidate = reset_normalize_origin_url($fields[$fieldKey]['stringValue'] ?? null);
                    if ($candidate !== null && ! in_array($candidate, $candidates, true)) {
                        $candidates[] = $candidate;
                    }
                }
            }
        }

        if ($candidates !== []) {
            @file_put_contents($cacheFile, (string) json_encode(['candidates' => $candidates, 'fetched_at' => time()]));
        }

        return $candidates;
    }
}

if (! function_exists('reset_resolve_backend_candidates')) {
    /**
     * Build ordered list of reachable PC backend origins excluding recently failed ones.
     *
     * @param  array<int, string>  $discoveredUrls
     * @return array<int, string>
     */
    function reset_resolve_backend_candidates(?string $envBackendUrl, array $discoveredUrls, int $offlineTtlSeconds = 10, ?string $excludedHost = null): array
    {
        $all = [];
        $envNormalized = reset_normalize_origin_url($envBackendUrl);
        if ($envNormalized !== null) {
            $all[] = $envNormalized;
        }
        foreach ($discoveredUrls as $url) {
            $normalized = reset_normalize_origin_url($url);
            if ($normalized !== null && ! in_array($normalized, $all, true)) {
                $all[] = $normalized;
            }
        }

        $excludedLower = $excludedHost !== null ? strtolower(trim($excludedHost)) : '';
        $active = [];
        foreach ($all as $origin) {
            $originHost = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?? ''));
            if ($excludedLower !== '' && $originHost === $excludedLower) {
                continue;
            }
            $marker = '/tmp/pc_tunnel_offline_'.sha1($origin);
            if (file_exists($marker) && (time() - (int) @filemtime($marker)) < $offlineTtlSeconds) {
                continue;
            }
            $active[] = $origin;
        }

        return $active;
    }
}

if (! function_exists('reset_rewrite_proxy_header_line')) {
    /**
     * Filter hop-by-hop headers and rewrite redirect/cookie domains from tunnel origin to public Vercel host.
     */
    function reset_rewrite_proxy_header_line(string $line, string $targetOrigin, string $publicOrigin, string $publicHost): ?string
    {
        $trimmed = trim($line);
        if ($trimmed === '' || stripos($trimmed, 'HTTP/') === 0) {
            return null;
        }

        $lower = strtolower($trimmed);
        foreach (['transfer-encoding:', 'connection:', 'content-length:', 'content-encoding:'] as $skipPrefix) {
            if (str_starts_with($lower, $skipPrefix)) {
                return null;
            }
        }

        $targetHost = (string) (parse_url($targetOrigin, PHP_URL_HOST) ?? '');

        if (str_starts_with($lower, 'location:') && $targetHost !== '') {
            $value = trim(substr($trimmed, strlen('Location:')));
            foreach (["https://{$targetHost}", "http://{$targetHost}"] as $originPrefix) {
                if (stripos($value, $originPrefix) === 0) {
                    return 'Location: '.$publicOrigin.substr($value, strlen($originPrefix));
                }
            }

            return "Location: {$value}";
        }

        if (str_starts_with($lower, 'set-cookie:') && $targetHost !== '') {
            $rewritten = preg_replace('/;\s*Domain=\.?'.preg_quote($targetHost, '/').'/i', '', $trimmed);

            return is_string($rewritten) ? $rewritten : $trimmed;
        }

        return $trimmed;
    }
}

if (! function_exists('reset_is_tunnel_error_response')) {
    function reset_is_tunnel_error_response(int $httpCode, string $body): bool
    {
        if (in_array($httpCode, [502, 503, 504, 530], true)) {
            return true;
        }

        if ($httpCode >= 500 && (str_contains($body, 'Error 1033') || str_contains($body, 'Cloudflare Tunnel'))) {
            return true;
        }

        return false;
    }
}

if (! function_exists('reset_extract_postgres_connection_parts')) {
    /**
     * Extract host/port/database/username/password when a full postgres URI was pasted into DB_HOST.
     *
     * @return array<string, string>
     */
    function reset_extract_postgres_connection_parts(string $rawHost): array
    {
        $trimmed = trim($rawHost);
        if (preg_match('/^postgres(?:ql)?:\/\//i', $trimmed) !== 1) {
            return [];
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed) || empty($parsed['host'])) {
            return [];
        }

        $parts = ['host' => (string) $parsed['host']];
        if (! empty($parsed['port'])) {
            $parts['port'] = (string) $parsed['port'];
        }
        if (! empty($parsed['path']) && trim((string) $parsed['path'], '/') !== '') {
            $parts['database'] = trim((string) $parsed['path'], '/');
        }
        if (! empty($parsed['user'])) {
            $parts['username'] = rawurldecode((string) $parsed['user']);
        }
        if (isset($parsed['pass']) && $parsed['pass'] !== '') {
            $parts['password'] = rawurldecode((string) $parsed['pass']);
        }

        return $parts;
    }
}

if (defined('RESET_PROXY_HELPERS_ONLY')) {
    return;
}

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$publicHost = (string) ($_SERVER['HTTP_HOST'] ?? 'e-commerce-clothing-gray.vercel.app');
$publicOrigin = 'https://'.$publicHost;

$dbConnection = getenv('DB_CONNECTION');
if (! is_string($dbConnection) || trim($dbConnection) === '') {
    $dbConnection = $_ENV['DB_CONNECTION'] ?? $_SERVER['DB_CONNECTION'] ?? '';
}
$isCloudDatabase = in_array(strtolower(trim((string) $dbConnection)), ['pgsql', 'mysql', 'mariadb'], true);

$setDefaultEnv = static function (string $key, string $value): void {
    $current = getenv($key);
    if (is_string($current) && trim($current) !== '') {
        return;
    }
    if (! empty($_ENV[$key]) || ! empty($_SERVER[$key])) {
        return;
    }
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
};

if ($isCloudDatabase) {
    $rawDbHost = getenv('DB_HOST');
    if (! is_string($rawDbHost) || trim($rawDbHost) === '') {
        $rawDbHost = (string) ($_ENV['DB_HOST'] ?? $_SERVER['DB_HOST'] ?? '');
    }
    $pgParts = reset_extract_postgres_connection_parts($rawDbHost);
    if ($pgParts !== []) {
        $setEnv = static function (string $key, string $value): void {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        };
        $getEnvVal = static function (string $key): string {
            $v = getenv($key);
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }

            return trim((string) ($_ENV[$key] ?? $_SERVER[$key] ?? ''));
        };

        $setEnv('DB_HOST', $pgParts['host']);
        if (! empty($pgParts['port']) && in_array($getEnvVal('DB_PORT'), ['', '5432', '3306'], true)) {
            $setEnv('DB_PORT', $pgParts['port']);
        }
        if (! empty($pgParts['database'])) {
            $setDefaultEnv('DB_DATABASE', $pgParts['database']);
        }
        if (! empty($pgParts['username']) && ! str_contains($getEnvVal('DB_USERNAME'), '.')) {
            $setEnv('DB_USERNAME', $pgParts['username']);
        }
        if (! empty($pgParts['password'])) {
            $curPass = $getEnvVal('DB_PASSWORD');
            if ($curPass === '' || str_contains($curPass, '%')) {
                $setEnv('DB_PASSWORD', $pgParts['password']);
            }
        }
    }

    $setDefaultEnv('SESSION_DRIVER', 'database');
    $setDefaultEnv('CACHE_STORE', 'database');
    $setDefaultEnv('CACHE_DRIVER', 'database');
} else {
    $setDefaultEnv('DB_CONNECTION', 'sqlite');
    $setDefaultEnv('DB_DATABASE', '/tmp/database.sqlite');
    $setDefaultEnv('SESSION_DRIVER', 'cookie');
    $setDefaultEnv('CACHE_STORE', 'array');
    $setDefaultEnv('CACHE_DRIVER', 'array');
}

$envBackendUrl = getenv('BACKEND_PC_URL');
if (! is_string($envBackendUrl) || trim($envBackendUrl) === '') {
    $envBackendUrl = $_ENV['BACKEND_PC_URL'] ?? $_SERVER['BACKEND_PC_URL'] ?? null;
}
$envNormalized = reset_normalize_origin_url(is_string($envBackendUrl) ? $envBackendUrl : null);

$hasCurl = extension_loaded('curl');
$discovered = $isCloudDatabase ? [] : reset_discover_firestore_tunnels();
$candidates = $isCloudDatabase ? [] : reset_resolve_backend_candidates($envNormalized, $discovered, 10, $publicHost);

if ($isCloudDatabase) {
    header('Cross-Origin-Opener-Policy: same-origin-allow-popups', true);
    header('X-Reset-Gateway: cloud-direct', true);
} elseif ($candidates !== [] && $hasCurl) {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $body = null;
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $rawBody = file_get_contents('php://input');
        if ($rawBody !== false && $rawBody !== '') {
            $body = $rawBody;
        } elseif (! empty($_POST)) {
            $body = http_build_query($_POST);
        }
    }

    $baseForwardHeaders = [
        'Bypass-Tunnel-Reminder: true',
        'X-Forwarded-Host: '.$publicHost,
        'X-Forwarded-Proto: https',
        'X-Forwarded-For: '.($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
        'X-Reset-Public-Host: '.$publicHost,
        'X-Reset-Public-Proto: https',
    ];

    $headersCaptured = [];
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $val) {
            $lower = strtolower((string) $name);
            if (in_array($lower, ['host', 'content-length', 'connection', 'accept-encoding', 'transfer-encoding'], true)) {
                continue;
            }
            $headersCaptured[$lower] = true;
            $baseForwardHeaders[] = "$name: $val";
        }
    }

    $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? null;
    if (! isset($headersCaptured['content-type']) && ! empty($contentType)) {
        $baseForwardHeaders[] = 'Content-Type: '.$contentType;
    }
    if (! isset($headersCaptured['cookie']) && ! empty($_SERVER['HTTP_COOKIE'])) {
        $baseForwardHeaders[] = 'Cookie: '.$_SERVER['HTTP_COOKIE'];
    }
    if (! isset($headersCaptured['accept']) && ! empty($_SERVER['HTTP_ACCEPT'])) {
        $baseForwardHeaders[] = 'Accept: '.$_SERVER['HTTP_ACCEPT'];
    }
    if (! isset($headersCaptured['authorization']) && ! empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $baseForwardHeaders[] = 'Authorization: '.$_SERVER['HTTP_AUTHORIZATION'];
    }
    if (! isset($headersCaptured['x-csrf-token']) && ! empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $baseForwardHeaders[] = 'X-CSRF-TOKEN: '.$_SERVER['HTTP_X_CSRF_TOKEN'];
    }
    if (! isset($headersCaptured['x-xsrf-token']) && ! empty($_SERVER['HTTP_X_XSRF_TOKEN'])) {
        $baseForwardHeaders[] = 'X-XSRF-TOKEN: '.$_SERVER['HTTP_X_XSRF_TOKEN'];
    }
    if (! isset($headersCaptured['user-agent']) && ! empty($_SERVER['HTTP_USER_AGENT'])) {
        $baseForwardHeaders[] = 'User-Agent: '.$_SERVER['HTTP_USER_AGENT'];
    }

    foreach ($candidates as $targetOrigin) {
        $targetUrl = rtrim($targetOrigin, '/').$uri;
        $ch = curl_init($targetUrl);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $baseForwardHeaders);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_NOSIGNAL, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, 12000);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 3500);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        $response = curl_exec($ch);
        $offlineMarker = '/tmp/pc_tunnel_offline_'.sha1($targetOrigin);

        if ($response !== false) {
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            curl_close($ch);

            $rawHeaders = substr($response, 0, $headerSize);
            $respBody = substr($response, $headerSize);

            if (! reset_is_tunnel_error_response($httpCode, $respBody)) {
                if (file_exists($offlineMarker)) {
                    @unlink($offlineMarker);
                }

                http_response_code($httpCode);
                header('Cross-Origin-Opener-Policy: same-origin-allow-popups', true);
                header('X-Reset-Gateway: proxied', true);

                foreach (explode("\r\n", $rawHeaders) as $line) {
                    $forwardedHeader = reset_rewrite_proxy_header_line($line, $targetOrigin, $publicOrigin, $publicHost);
                    if ($forwardedHeader !== null) {
                        header($forwardedHeader, false);
                    }
                }

                echo $respBody;
                exit;
            }

            @touch($offlineMarker);
            header("X-Gateway-Fallback: tunnel-http-{$httpCode}", false);
        } else {
            $err = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);
            @touch($offlineMarker);
            header("X-Gateway-Fallback: curl-err-{$errno}-{$err}", false);
        }
    }
    header('X-Reset-Gateway: fallback-tunnel-unreachable', true);
} elseif (! $hasCurl) {
    header('X-Reset-Gateway: fallback-no-curl', true);
} else {
    header('X-Reset-Gateway: fallback-no-candidates', true);
}

// ---------------------------------------------------------
// Local Vercel Serverless Fallback (if PC is offline)
// ---------------------------------------------------------
$dirs = [
    '/tmp/storage/framework/views',
    '/tmp/storage/framework/cache/data',
    '/tmp/storage/framework/sessions',
    '/tmp/storage/logs',
    '/tmp/bootstrap/cache',
];

foreach ($dirs as $dir) {
    if (! is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

$dbSource = dirname(__DIR__).'/database/database.sqlite';
$dbTarget = '/tmp/database.sqlite';

if (! $isCloudDatabase && ! file_exists($dbTarget)) {
    if (file_exists($dbSource)) {
        @copy($dbSource, $dbTarget);
    } else {
        @touch($dbTarget);
    }
}

$schemaMarker = '/tmp/.reset_firebase_schema_v1';
if (! $isCloudDatabase && ! file_exists($schemaMarker) && file_exists($dbTarget) && class_exists(PDO::class)) {
    try {
        $pdo = new PDO('sqlite:'.$dbTarget);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $cols = $pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (is_array($cols) && ! empty($cols) && ! in_array('firebase_uid', $cols, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN firebase_uid VARCHAR(128) NULL');
            $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS users_firebase_uid_unique ON users (firebase_uid)');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS fcm_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, token VARCHAR(512) NOT NULL, platform VARCHAR(24) NOT NULL DEFAULT 'android', device_name VARCHAR(100) NULL, last_seen_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL, FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE)");
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS fcm_tokens_token_unique ON fcm_tokens (token)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS fcm_tokens_user_id_index ON fcm_tokens (user_id)');
        @touch($schemaMarker);
    } catch (Throwable) {
        // Leave schema untouched if inspected outside a migrated database.
    }
}

// Prevent Symfony/Laravel from stripping "/api" when Vercel invokes /api/index.php
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require __DIR__.'/../public/index.php';
