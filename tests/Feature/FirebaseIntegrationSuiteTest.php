<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\ApiToken;
use App\Models\Cart;
use App\Models\Category;
use App\Models\FcmToken;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Firebase\FirebaseAuthTokenVerifier;
use App\Services\FirebaseFirestoreService;
use App\Services\FirebaseMessagingService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class FirebaseIntegrationSuiteTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{private_key: string, public_key: string, cert_pem: string}
     */
    private function generateRsaKeypairAndCertificate(): array
    {
        $tempConfig = tempnam(sys_get_temp_dir(), 'reset_openssl_');
        if ($tempConfig !== false) {
            file_put_contents($tempConfig, "[req]\ndistinguished_name=req_dn\n[req_dn]\n");
        }

        $keyOptions = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        if (is_string($tempConfig)) {
            $keyOptions['config'] = $tempConfig;
        }

        $resource = @openssl_pkey_new($keyOptions);
        if ($resource === false) {
            if (is_string($tempConfig)) {
                @unlink($tempConfig);
            }
            $this->fail('OpenSSL RSA key generation failed.');
        }

        $privateKey = '';
        $exportOptions = is_string($tempConfig) ? ['config' => $tempConfig] : [];
        openssl_pkey_export($resource, $privateKey, null, $exportOptions);
        $details = openssl_pkey_get_details($resource);

        $csrOptions = is_string($tempConfig) ? ['config' => $tempConfig] : [];
        $csr = openssl_csr_new(['commonName' => 'securetoken.google.com'], $resource, $csrOptions);
        $this->assertNotFalse($csr);
        $x509 = openssl_csr_sign($csr, null, $resource, 7, $csrOptions);
        $this->assertNotFalse($x509);

        $certPem = '';
        openssl_x509_export($x509, $certPem);

        if (is_string($tempConfig)) {
            @unlink($tempConfig);
        }

        return [
            'private_key' => $privateKey,
            'public_key' => (string) ($details['key'] ?? ''),
            'cert_pem' => $certPem,
        ];
    }

    /**
     * @param  array<string, mixed>  $claimsOverrides
     * @param  array<string, mixed>  $headerOverrides
     */
    private function signFirebaseIdToken(
        string $privateKey,
        string $projectId = 'reset-store-demo',
        array $claimsOverrides = [],
        array $headerOverrides = []
    ): string {
        $now = time();

        $header = array_merge([
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => 'kid-primary',
        ], $headerOverrides);

        $claims = array_merge([
            'iss' => "https://securetoken.google.com/{$projectId}",
            'aud' => $projectId,
            'sub' => 'firebase-uid-default',
            'auth_time' => $now - 30,
            'iat' => $now - 30,
            'exp' => $now + 3600,
            'email' => 'customer@reset.store',
            'email_verified' => true,
            'name' => 'Sophea Sok',
        ], $claimsOverrides);

        $headerB64 = $this->base64UrlEncode((string) json_encode($header, JSON_THROW_ON_ERROR));
        $claimsB64 = $this->base64UrlEncode((string) json_encode($claims, JSON_THROW_ON_ERROR));
        $signingInput = "{$headerB64}.{$claimsB64}";

        $signature = '';
        openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return "{$signingInput}.".$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }

        return (string) base64_decode($padded, true);
    }

    public function test_firebase_login_creates_customer_merges_cart_and_links_existing_customer(): void
    {
        Cache::flush();
        config(['firebase.project_id' => 'reset-store-demo']);
        $crypto = $this->generateRsaKeypairAndCertificate();

        Http::fake([
            FirebaseAuthTokenVerifier::CERTS_URL => Http::response([
                'kid-primary' => $crypto['cert_pem'],
            ], 200),
        ]);

        $category = Category::factory()->create();
        $product = Product::factory()->create(['category_id' => $category->id, 'base_price_cents' => 110000]);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price_cents' => 110000,
            'stock_quantity' => 10,
        ]);

        $guestCart = Cart::create([
            'session_id' => 'guest-fb-cart-1',
            'user_id' => null,
        ]);
        $guestCart->items()->create([
            'product_variant_id' => $variant->id,
            'quantity' => 2,
        ]);

        $idToken = $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [
            'sub' => 'fb-uid-alice-01',
            'email' => '  ALICE@Reset.Store ',
            'email_verified' => true,
            'name' => 'Alice Meas',
        ]);

        $createRes = $this->withHeaders([
            'X-Cart-Token' => 'guest-fb-cart-1',
        ])->postJson('/api/v1/auth/firebase-login', [
            'id_token' => $idToken,
            'phone' => '012888999',
            'device_name' => 'iphone-16',
        ]);

        $createRes->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.email', 'alice@reset.store')
            ->assertJsonPath('user.firebase_uid', 'fb-uid-alice-01')
            ->assertJsonPath('user.role', UserRole::Customer->value)
            ->assertJsonPath('user.phone', '012888999')
            ->assertJsonPath('cart.item_count', 2)
            ->assertJsonPath('cart.cart_token', null);

        $this->assertNotNull($createRes->json('user.email_verified_at'));
        $this->assertDatabaseMissing('carts', ['id' => $guestCart->id]);
        $this->assertDatabaseHas('users', [
            'email' => 'alice@reset.store',
            'firebase_uid' => 'fb-uid-alice-01',
            'role' => UserRole::Customer->value,
        ]);

        $plainToken = (string) $createRes->json('token');
        $this->withToken($plainToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.firebase_uid', 'fb-uid-alice-01');

        // Existing customer without firebase_uid links cleanly by normalized email
        $existingCustomer = User::factory()->unverified()->create([
            'name' => 'Existing Customer',
            'email' => 'existing@reset.store',
            'role' => UserRole::Customer,
            'firebase_uid' => null,
        ]);

        $linkToken = $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [
            'sub' => 'fb-uid-existing-99',
            'email' => 'EXISTING@reset.store',
            'email_verified' => true,
        ]);

        $this->postJson('/api/v1/auth/firebase-login', [
            'id_token' => $linkToken,
        ])->assertOk()
            ->assertJsonPath('user.id', $existingCustomer->id)
            ->assertJsonPath('user.firebase_uid', 'fb-uid-existing-99');

        $this->assertNotNull($existingCustomer->fresh()?->email_verified_at);
        $this->assertSame('fb-uid-existing-99', $existingCustomer->fresh()?->firebase_uid);
    }

    public function test_firebase_login_rejects_invalid_signature_expired_and_bad_claims_with_401(): void
    {
        Cache::flush();
        config(['firebase.project_id' => 'reset-store-demo']);
        $crypto = $this->generateRsaKeypairAndCertificate();
        $otherCrypto = $this->generateRsaKeypairAndCertificate();

        Http::fake([
            FirebaseAuthTokenVerifier::CERTS_URL => Http::response([
                'kid-primary' => $crypto['cert_pem'],
            ], 200),
        ]);

        $badCases = [
            'wrong signature' => $this->signFirebaseIdToken($otherCrypto['private_key']),
            'expired token' => $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', ['exp' => time() - 10]),
            'wrong aud' => $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', ['aud' => 'wrong-project']),
            'wrong iss' => $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', ['iss' => 'https://securetoken.google.com/wrong-project']),
            'unknown kid' => $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [], ['kid' => 'kid-missing']),
            'future iat' => $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', ['iat' => time() + 600]),
            'future auth_time' => $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', ['auth_time' => time() + 600]),
            'wrong alg' => $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [], ['alg' => 'HS256']),
            'empty sub' => $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', ['sub' => '']),
        ];

        foreach ($badCases as $label => $badToken) {
            $this->postJson('/api/v1/auth/firebase-login', [
                'id_token' => $badToken,
            ])->assertUnauthorized()
                ->assertJsonPath('code', 'INVALID_FIREBASE_TOKEN');
        }

        // Certs were cached via Cache::remember after the first request
        Http::assertSentCount(1);
    }

    public function test_register_and_login_support_optional_firebase_id_token_binding(): void
    {
        Cache::flush();
        config(['firebase.project_id' => 'reset-store-demo']);
        $crypto = $this->generateRsaKeypairAndCertificate();

        Http::fake([
            FirebaseAuthTokenVerifier::CERTS_URL => Http::response([
                'kid-primary' => $crypto['cert_pem'],
            ], 200),
        ]);

        // Mismatched email rejected on register
        $mismatchedToken = $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [
            'sub' => 'fb-uid-reg-mismatch',
            'email' => 'someone-else@reset.store',
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Vanna',
            'email' => 'vanna@reset.store',
            'phone' => '012111222',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'firebase_id_token' => $mismatchedToken,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        $this->assertDatabaseMissing('users', ['email' => 'vanna@reset.store']);

        // Matching email binds firebase_uid cleanly on register
        $matchingRegisterToken = $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [
            'sub' => 'fb-uid-reg-vanna',
            'email' => 'vanna@reset.store',
            'email_verified' => true,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Vanna',
            'email' => 'vanna@reset.store',
            'phone' => '012111222',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'firebase_id_token' => $matchingRegisterToken,
        ])->assertCreated()
            ->assertJsonPath('user.firebase_uid', 'fb-uid-reg-vanna');

        // Login binds firebase_uid for an unlinked user when email matches
        $loginUser = User::factory()->unverified()->create([
            'email' => 'dara@reset.store',
            'password' => bcrypt('Pass12345!'),
            'firebase_uid' => null,
        ]);

        $matchingLoginToken = $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [
            'sub' => 'fb-uid-login-dara',
            'email' => 'dara@reset.store',
            'email_verified' => true,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'dara@reset.store',
            'password' => 'Pass12345!',
            'firebase_id_token' => $matchingLoginToken,
        ])->assertOk()
            ->assertJsonPath('user.firebase_uid', 'fb-uid-login-dara');

        $this->assertSame('fb-uid-login-dara', $loginUser->fresh()?->firebase_uid);
        $this->assertNotNull($loginUser->fresh()?->email_verified_at);
    }

    public function test_account_fcm_token_endpoints_register_update_and_delete_with_ownership(): void
    {
        $this->postJson('/api/v1/account/fcm-token', ['token' => 'tok-unauth'])
            ->assertUnauthorized();

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $tokenA = ApiToken::issueFor($userA)['plainTextToken'];
        $tokenB = ApiToken::issueFor($userB)['plainTextToken'];

        $this->withToken($tokenA)
            ->postJson('/api/v1/account/fcm-token', [
                'token' => 'fcm-device-token-001',
                'platform' => 'android',
                'device_name' => 'Pixel 8 Pro',
            ])
            ->assertOk()
            ->assertJsonPath('fcm_token.platform', 'android')
            ->assertJsonPath('fcm_token.device_name', 'Pixel 8 Pro');

        $this->assertDatabaseHas('fcm_tokens', [
            'user_id' => $userA->id,
            'token' => 'fcm-device-token-001',
            'platform' => 'android',
        ]);

        // Re-registering same FCM token under user B reassigns ownership cleanly
        $this->withToken($tokenB)
            ->postJson('/api/v1/account/fcm-token', [
                'token' => 'fcm-device-token-001',
                'platform' => 'ios',
                'device_name' => 'iPhone 15',
            ])
            ->assertOk()
            ->assertJsonPath('fcm_token.platform', 'ios');

        $this->assertSame(1, FcmToken::where('token', 'fcm-device-token-001')->count());
        $this->assertDatabaseHas('fcm_tokens', [
            'user_id' => $userB->id,
            'token' => 'fcm-device-token-001',
            'platform' => 'ios',
        ]);

        // User A cannot delete User B's token
        $this->withToken($tokenA)
            ->deleteJson('/api/v1/account/fcm-token', [
                'token' => 'fcm-device-token-001',
            ])
            ->assertOk()
            ->assertJsonPath('deleted', false);

        $this->assertDatabaseHas('fcm_tokens', ['token' => 'fcm-device-token-001']);

        // User B deletes their own token
        $this->withToken($tokenB)
            ->deleteJson('/api/v1/account/fcm-token', [
                'token' => 'fcm-device-token-001',
            ])
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('fcm_tokens', ['token' => 'fcm-device-token-001']);
    }

    public function test_build_order_payload_includes_firebase_uid_items_and_zero_pii(): void
    {
        $user = User::factory()->create([
            'email' => 'private-buyer@reset.store',
            'phone' => '+85599888777',
            'firebase_uid' => 'fb-uid-order-owner',
        ]);

        $order = Order::factory()->create([
            'user_id' => $user->id,
            'number' => 'RST-ORD-FB-1',
            'email' => 'private-buyer@reset.store',
            'phone' => '+85599888777',
            'shipping_address' => [
                'name' => 'Private Buyer',
                'province' => 'Siem Reap',
                'district' => 'Svay Dangkum',
                'street_address' => 'Secret Street 42',
            ],
            'billing_address' => [
                'street_address' => 'Secret Billing 42',
            ],
            'customer_notes' => 'Call on arrival secret note',
            'subtotal_cents' => 150000,
            'total_cents' => 150000,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_name' => 'RESET Boxy Heavy Tee',
            'variant_label' => 'Size: L / Color: Onyx Black',
            'sku' => 'RST-TEE-L-BLK',
            'price_cents' => 75000,
            'quantity' => 2,
            'subtotal_cents' => 150000,
        ]);

        $firestore = app(FirebaseFirestoreService::class);
        $payload = $firestore->buildOrderPayload($order->fresh());

        $this->assertSame($user->id, $payload['user_id']);
        $this->assertSame('fb-uid-order-owner', $payload['firebase_uid']);
        $this->assertSame('Siem Reap', $payload['province']);
        $this->assertSame(1, $payload['items_count']);
        $this->assertNotNull($payload['created_at']);
        $this->assertSame([[
            'product_name' => 'RESET Boxy Heavy Tee',
            'variant_label' => 'Size: L / Color: Onyx Black',
            'quantity' => 2,
            'unit_price_cents' => 75000,
            'subtotal_cents' => 150000,
        ]], $payload['items']);

        $encoded = json_encode($firestore->toFirestoreFields($payload), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('private-buyer@reset.store', $encoded);
        $this->assertStringNotContainsString('+85599888777', $encoded);
        $this->assertStringNotContainsString('Secret Street 42', $encoded);
        $this->assertStringNotContainsString('Secret Billing 42', $encoded);
        $this->assertStringNotContainsString('Call on arrival secret note', $encoded);
    }

    public function test_fcm_messaging_service_sends_v1_notifications_and_prunes_unregistered_tokens(): void
    {
        Cache::flush();
        $crypto = $this->generateRsaKeypairAndCertificate();

        config([
            'firebase.enabled' => true,
            'firebase.project_id' => 'reset-store-demo',
            'firebase.credentials_json' => json_encode([
                'project_id' => 'reset-store-demo',
                'client_email' => 'fcm-bot@reset-store-demo.iam.gserviceaccount.com',
                'private_key' => $crypto['private_key'],
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ], JSON_THROW_ON_ERROR),
        ]);

        $user = User::factory()->create(['firebase_uid' => 'fb-uid-push-user']);
        FcmToken::create([
            'user_id' => $user->id,
            'token' => 'fcm-valid-device-1',
            'platform' => 'android',
        ]);
        FcmToken::create([
            'user_id' => $user->id,
            'token' => 'fcm-unregistered-device-2',
            'platform' => 'ios',
        ]);

        $order = Order::factory()->create([
            'user_id' => $user->id,
            'number' => 'RST-PUSH-101',
            'status' => OrderStatus::Shipped,
            'shipping_carrier' => 'J&T Express',
            'tracking_number' => 'JT999888KH',
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fcm-oauth-token',
                'expires_in' => 3600,
            ], 200),
            'https://fcm.googleapis.com/v1/projects/reset-store-demo/messages:send' => function (HttpClientRequest $request) {
                $token = (string) ($request->data()['message']['token'] ?? '');
                if ($token === 'fcm-unregistered-device-2') {
                    return Http::response([
                        'error' => [
                            'code' => 404,
                            'status' => 'NOT_FOUND',
                            'details' => [
                                ['errorCode' => 'UNREGISTERED'],
                            ],
                        ],
                    ], 404);
                }

                return Http::response(['name' => 'projects/reset-store-demo/messages/0:1234'], 200);
            },
        ]);

        $messaging = app(FirebaseMessagingService::class);
        $sent = $messaging->sendOrderStatusNotification($order);

        $this->assertSame(1, $sent);
        $this->assertDatabaseHas('fcm_tokens', ['token' => 'fcm-valid-device-1']);
        $this->assertDatabaseMissing('fcm_tokens', ['token' => 'fcm-unregistered-device-2']);

        // Verify OAuth2 JWT requested firebase.messaging scope
        Http::assertSent(function (HttpClientRequest $req): bool {
            if ($req->url() !== 'https://oauth2.googleapis.com/token') {
                return false;
            }
            $assertion = (string) ($req->data()['assertion'] ?? '');
            $parts = explode('.', $assertion);
            if (count($parts) !== 3) {
                return false;
            }
            $claims = json_decode($this->base64UrlDecode($parts[1]), true);

            return ($claims['scope'] ?? null) === FirebaseMessagingService::MESSAGING_SCOPE;
        });

        // Verify FCM v1 message structure
        Http::assertSent(static function (HttpClientRequest $req): bool {
            if ($req->url() !== 'https://fcm.googleapis.com/v1/projects/reset-store-demo/messages:send') {
                return false;
            }
            $msg = $req->data()['message'] ?? [];
            if (($msg['token'] ?? null) !== 'fcm-valid-device-1') {
                return false;
            }

            return ($msg['notification']['title'] ?? null) === 'RESET • Order #RST-PUSH-101'
                && str_contains((string) ($msg['notification']['body'] ?? ''), 'J&T Express')
                && str_contains((string) ($msg['notification']['body'] ?? ''), 'JT999888KH')
                && ($msg['data']['type'] ?? null) === 'order_status'
                && ($msg['data']['order_number'] ?? null) === 'RST-PUSH-101'
                && ($msg['data']['status'] ?? null) === 'shipped'
                && ($msg['data']['tracking_number'] ?? null) === 'JT999888KH'
                && ($msg['data']['shipping_carrier'] ?? null) === 'J&T Express';
        });
    }

    public function test_order_service_finalize_paid_and_expire_payment_trigger_fcm_push(): void
    {
        Cache::flush();
        $crypto = $this->generateRsaKeypairAndCertificate();

        config([
            'firebase.enabled' => true,
            'firebase.sync_on_write' => false,
            'firebase.project_id' => 'reset-store-demo',
            'firebase.credentials_json' => json_encode([
                'project_id' => 'reset-store-demo',
                'client_email' => 'fcm-bot@reset-store-demo.iam.gserviceaccount.com',
                'private_key' => $crypto['private_key'],
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ], JSON_THROW_ON_ERROR),
        ]);

        $user = User::factory()->create();
        FcmToken::create([
            'user_id' => $user->id,
            'token' => 'fcm-order-lifecycle-token',
            'platform' => 'android',
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            'https://fcm.googleapis.com/v1/projects/reset-store-demo/messages:send' => Http::response(['name' => 'msg/1'], 200),
        ]);

        $orderService = app(OrderService::class);

        $paidOrder = Order::factory()->create([
            'user_id' => $user->id,
            'number' => 'RST-PAID-PUSH',
            'status' => OrderStatus::PendingPayment,
        ]);
        $paidPayment = Payment::factory()->create([
            'order_id' => $paidOrder->id,
            'status' => PaymentStatus::Pending,
        ]);

        $this->assertTrue($orderService->finalizePaidOrder($paidPayment, ['ok' => true]));

        $expiredOrder = Order::factory()->create([
            'user_id' => $user->id,
            'number' => 'RST-EXP-PUSH',
            'status' => OrderStatus::PendingPayment,
        ]);
        $expiredPayment = Payment::factory()->create([
            'order_id' => $expiredOrder->id,
            'status' => PaymentStatus::Pending,
        ]);

        $this->assertTrue($orderService->expirePayment($expiredPayment));

        Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'fcm.googleapis.com')
            && ($req->data()['message']['data']['order_number'] ?? null) === 'RST-PAID-PUSH'
            && ($req->data()['message']['data']['status'] ?? null) === 'paid'
        );

        Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'fcm.googleapis.com')
            && ($req->data()['message']['data']['order_number'] ?? null) === 'RST-EXP-PUSH'
            && ($req->data()['message']['data']['status'] ?? null) === 'expired'
        );
    }

    public function test_remote_config_template_and_firebase_json_are_valid(): void
    {
        $firebaseJson = json_decode((string) file_get_contents(base_path('firebase.json')), true);
        $this->assertIsArray($firebaseJson);
        $this->assertSame('remote_config.json', $firebaseJson['remoteconfig']['template'] ?? null);
        $this->assertSame('firestore.rules', $firebaseJson['firestore']['rules'] ?? null);

        $remoteConfig = json_decode((string) file_get_contents(base_path('remote_config.json')), true);
        $this->assertIsArray($remoteConfig);
        $params = $remoteConfig['parameters'] ?? [];
        $this->assertSame('true', $params['promo_banner_enabled']['defaultValue']['value'] ?? null);
        $this->assertSame('#111111', $params['promo_banner_bg_hex']['defaultValue']['value'] ?? null);
        $this->assertArrayHasKey('promo_banner_en', $params);
        $this->assertArrayHasKey('promo_banner_km', $params);
    }

    public function test_oauth2_access_tokens_are_cached_separately_per_scope(): void
    {
        Cache::flush();
        $crypto = $this->generateRsaKeypairAndCertificate();
        $credentials = [
            'project_id' => 'reset-store-demo',
            'client_email' => 'sync-bot@reset-store-demo.iam.gserviceaccount.com',
            'private_key' => $crypto['private_key'],
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];

        $counter = 0;
        Http::fake([
            'https://oauth2.googleapis.com/token' => function () use (&$counter) {
                $counter++;

                return Http::response([
                    'access_token' => "scoped-token-{$counter}",
                    'expires_in' => 3600,
                ], 200);
            },
        ]);

        $firestore = app(FirebaseFirestoreService::class);

        $datastoreToken1 = $firestore->getAccessToken($credentials, 'https://www.googleapis.com/auth/datastore');
        $datastoreToken2 = $firestore->getAccessToken($credentials, 'https://www.googleapis.com/auth/datastore');
        $messagingToken1 = $firestore->getAccessToken($credentials, FirebaseMessagingService::MESSAGING_SCOPE);
        $messagingToken2 = $firestore->getAccessToken($credentials, FirebaseMessagingService::MESSAGING_SCOPE);

        $this->assertSame('scoped-token-1', $datastoreToken1);
        $this->assertSame($datastoreToken1, $datastoreToken2);
        $this->assertSame('scoped-token-2', $messagingToken1);
        $this->assertSame($messagingToken1, $messagingToken2);
        Http::assertSentCount(2);
    }

    public function test_admin_user_cannot_auto_link_via_firebase_login_and_filament_shipping_triggers_custom_fcm(): void
    {
        Cache::flush();
        $crypto = $this->generateRsaKeypairAndCertificate();

        config([
            'firebase.enabled' => true,
            'firebase.sync_on_write' => false,
            'firebase.project_id' => 'reset-store-demo',
            'firebase.credentials_json' => json_encode([
                'project_id' => 'reset-store-demo',
                'client_email' => 'fcm-bot@reset-store-demo.iam.gserviceaccount.com',
                'private_key' => $crypto['private_key'],
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ], JSON_THROW_ON_ERROR),
        ]);

        Http::fake([
            FirebaseAuthTokenVerifier::CERTS_URL => Http::response([
                'kid-primary' => $crypto['cert_pem'],
            ], 200),
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fcm-admin-tok',
                'expires_in' => 3600,
            ], 200),
            'https://fcm.googleapis.com/v1/projects/reset-store-demo/messages:send' => Http::response([
                'name' => 'projects/reset-store-demo/messages/0:999',
            ], 200),
        ]);

        $admin = User::factory()->create([
            'email' => 'admin@reset.store',
            'role' => UserRole::Admin,
            'firebase_uid' => null,
        ]);

        $adminIdToken = $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [
            'sub' => 'fb-uid-admin-attempt',
            'email' => 'admin@reset.store',
        ]);

        $this->postJson('/api/v1/auth/firebase-login', [
            'id_token' => $adminIdToken,
        ])->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $customer = User::factory()->create(['role' => UserRole::Customer]);
        FcmToken::create([
            'user_id' => $customer->id,
            'token' => 'fcm-filament-shipping-token',
            'platform' => 'android',
        ]);

        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'number' => 'RST-FILAMENT-1',
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
        ]);

        $this->actingAs($admin, 'admin');

        Livewire::test(ListOrders::class)
            ->callTableAction('update_shipping', $order, data: [
                'status' => OrderStatus::Shipped->value,
                'shipping_carrier' => 'Virak Buntham',
                'tracking_number' => 'VB555444KH',
                'status_message' => 'Courier picked up your parcel in Phnom Penh.',
                'notify_customer' => false,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(OrderStatus::Shipped, $order->fresh()?->status);

        Http::assertSent(static function (HttpClientRequest $req): bool {
            if (! str_contains($req->url(), 'fcm.googleapis.com')) {
                return false;
            }
            $msg = $req->data()['message'] ?? [];

            return ($msg['token'] ?? null) === 'fcm-filament-shipping-token'
                && ($msg['notification']['body'] ?? null) === 'Courier picked up your parcel in Phnom Penh.'
                && ($msg['data']['status'] ?? null) === 'shipped'
                && ($msg['data']['shipping_carrier'] ?? null) === 'Virak Buntham'
                && ($msg['data']['tracking_number'] ?? null) === 'VB555444KH';
        });
    }

    public function test_web_google_firebase_login_authenticates_customer_and_renders_google_and_forgot_password_views(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('google-signin-btn', false)
            ->assertSee('signInWithPopup', false)
            ->assertSee('signInWithRedirect', false)
            ->assertSee('getRedirectResult', false)
            ->assertSee('e-commerce-clothing-gray.vercel.app', false)
            ->assertSee('/forgot-password', false);

        $this->get('/register')
            ->assertOk()
            ->assertSee('google-signin-btn', false)
            ->assertSee('signInWithRedirect', false);

        $this->get('/forgot-password')
            ->assertOk()
            ->assertSee('forgot-password-form', false);

        Cache::flush();
        $crypto = $this->generateRsaKeypairAndCertificate();

        Http::fake([
            FirebaseAuthTokenVerifier::CERTS_URL => Http::response([
                'kid-primary' => $crypto['cert_pem'],
            ], 200),
        ]);

        config(['firebase.project_id' => 'reset-store-demo']);

        $validToken = $this->signFirebaseIdToken($crypto['private_key'], 'reset-store-demo', [
            'sub' => 'fb-web-google-uid-1',
            'email' => 'google.web@reset.store',
            'name' => 'Vanna Sok',
            'email_verified' => true,
        ]);

        $this->postJson('/auth/firebase-login', [
            'id_token' => $validToken,
        ])->assertOk()
            ->assertJsonStructure(['redirect']);

        $this->assertAuthenticated('web');
        $this->assertDatabaseHas('users', [
            'email' => 'google.web@reset.store',
            'firebase_uid' => 'fb-web-google-uid-1',
        ]);

        // Ensure invalid tokens fail with 401
        auth('web')->logout();
        $this->postJson('/auth/firebase-login', [
            'id_token' => 'not.a.valid.jwt',
        ])->assertUnauthorized();
    }
}
