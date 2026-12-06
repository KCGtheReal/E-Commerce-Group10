<?php

declare(strict_types=1);

namespace App\Services\Firebase;

use App\Services\FirebaseFirestoreService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FirebaseAuthTokenVerifier
{
    public const CERTS_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';

    public const CERTS_CACHE_KEY = 'firebase.auth.securetoken_x509_certs';

    private const CLOCK_SKEW_SECONDS = 300;

    public function __construct(
        private readonly FirebaseFirestoreService $firestoreService
    ) {}

    /**
     * Verify a Firebase Authentication ID token (RS256) using Google's public X.509 certificates.
     *
     * @return array<string, mixed>
     */
    public function verify(string $idToken, ?int $now = null): array
    {
        $trimmedToken = trim($idToken);
        $segments = explode('.', $trimmedToken);
        if (count($segments) !== 3 || $segments[0] === '' || $segments[1] === '' || $segments[2] === '') {
            throw new RuntimeException('Malformed Firebase ID token.');
        }

        [$headerSegment, $payloadSegment, $signatureSegment] = $segments;

        $header = $this->decodeJsonSegment($headerSegment, 'header');
        if (($header['alg'] ?? null) !== 'RS256') {
            throw new RuntimeException('Invalid Firebase ID token algorithm.');
        }

        $kid = $header['kid'] ?? null;
        if (! is_string($kid) || trim($kid) === '') {
            throw new RuntimeException('Firebase ID token header is missing a valid key id (kid).');
        }

        $certs = $this->fetchPublicCertificates();
        $certPem = $certs[$kid] ?? null;
        if (! is_string($certPem) || trim($certPem) === '') {
            throw new RuntimeException('Firebase ID token key id (kid) was not found in Google X.509 certificates.');
        }

        $signature = $this->base64UrlDecode($signatureSegment);
        if ($signature === '') {
            throw new RuntimeException('Invalid Firebase ID token signature encoding.');
        }

        $publicKey = @openssl_pkey_get_public($certPem);
        if ($publicKey === false) {
            throw new RuntimeException('Unable to extract public key from Firebase X.509 certificate.');
        }

        $verified = @openssl_verify(
            "{$headerSegment}.{$payloadSegment}",
            $signature,
            $publicKey,
            OPENSSL_ALGO_SHA256
        );
        if ($verified !== 1) {
            throw new RuntimeException('Firebase ID token RS256 signature verification failed.');
        }

        $claims = $this->decodeJsonSegment($payloadSegment, 'payload');
        $projectId = $this->firestoreService->resolveProjectId();
        if ($projectId === '') {
            throw new RuntimeException('Firebase project_id is not configured.');
        }

        if (($claims['iss'] ?? null) !== "https://securetoken.google.com/{$projectId}") {
            throw new RuntimeException('Firebase ID token issuer (iss) does not match project.');
        }

        if (($claims['aud'] ?? null) !== $projectId) {
            throw new RuntimeException('Firebase ID token audience (aud) does not match project.');
        }

        $sub = isset($claims['sub']) && is_string($claims['sub']) ? trim($claims['sub']) : '';
        if ($sub === '' || mb_strlen($sub) > 128) {
            throw new RuntimeException('Firebase ID token subject (sub) must be a non-empty string.');
        }

        $currentTime = $now ?? time();
        $exp = $this->extractTimestampClaim($claims, 'exp');
        if ($exp <= $currentTime) {
            throw new RuntimeException('Firebase ID token has expired.');
        }

        $iat = $this->extractTimestampClaim($claims, 'iat');
        if ($iat > ($currentTime + self::CLOCK_SKEW_SECONDS)) {
            throw new RuntimeException('Firebase ID token issued-at (iat) is in the future.');
        }

        $authTime = $this->extractTimestampClaim($claims, 'auth_time');
        if ($authTime > ($currentTime + self::CLOCK_SKEW_SECONDS)) {
            throw new RuntimeException('Firebase ID token auth_time is in the future.');
        }

        $email = isset($claims['email']) && is_string($claims['email'])
            ? strtolower(trim($claims['email']))
            : null;

        $name = isset($claims['name']) && is_string($claims['name'])
            ? trim($claims['name'])
            : null;

        $phoneNumber = isset($claims['phone_number']) && is_string($claims['phone_number'])
            ? trim($claims['phone_number'])
            : null;

        return array_merge($claims, [
            'uid' => $sub,
            'sub' => $sub,
            'email' => $email !== '' ? $email : null,
            'email_verified' => (bool) ($claims['email_verified'] ?? false),
            'name' => $name !== '' ? $name : null,
            'phone_number' => $phoneNumber !== '' ? $phoneNumber : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchPublicCertificates(): array
    {
        /** @var array<string, mixed> $certs */
        $certs = Cache::remember(self::CERTS_CACHE_KEY, 3600, function (): array {
            $response = Http::acceptJson()
                ->timeout((int) config('firebase.timeout_seconds', 10))
                ->get(self::CERTS_URL);

            if (! $response->successful()) {
                throw new RuntimeException('Failed to fetch Google Firebase X.509 certificates (HTTP '.$response->status().').');
            }

            $decoded = $response->json();
            if (! is_array($decoded) || $decoded === []) {
                throw new RuntimeException('Google Firebase X.509 certificates payload was empty.');
            }

            return $decoded;
        });

        return $certs;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonSegment(string $segment, string $label): array
    {
        $raw = $this->base64UrlDecode($segment);
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw new RuntimeException("Invalid Firebase ID token {$label} JSON.");
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function extractTimestampClaim(array $claims, string $key): int
    {
        if (! array_key_exists($key, $claims)) {
            throw new RuntimeException("Firebase ID token is missing required '{$key}' claim.");
        }

        $value = $claims[$key];
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new RuntimeException("Firebase ID token '{$key}' claim must be numeric.");
        }

        $intValue = (int) $value;
        if ($intValue < 0) {
            throw new RuntimeException("Firebase ID token '{$key}' claim must be non-negative.");
        }

        return $intValue;
    }

    private function base64UrlDecode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64url encoding in Firebase ID token.');
        }

        return $decoded;
    }
}
