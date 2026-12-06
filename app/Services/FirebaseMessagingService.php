<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\FcmToken;
use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class FirebaseMessagingService
{
    public const MESSAGING_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function __construct(
        private readonly FirebaseFirestoreService $firestoreService
    ) {}

    /**
     * Send an FCM HTTP v1 push notification to all registered devices for the order owner.
     * Returns the count of successfully delivered device notifications.
     */
    public function sendOrderStatusNotification(Order $order, ?string $customMessage = null): int
    {
        if (! $this->firestoreService->isEnabled() || $order->user_id === null) {
            return 0;
        }

        $tokens = FcmToken::query()
            ->where('user_id', $order->user_id)
            ->get();

        if ($tokens->isEmpty()) {
            return 0;
        }

        $credentials = $this->firestoreService->resolveCredentials();
        $projectId = $this->firestoreService->resolveProjectId($credentials);

        if (! $credentials || $projectId === '') {
            Log::warning('FCM notification skipped: missing Firebase credentials or project_id.', [
                'order_id' => $order->id,
                'order_number' => $order->number,
            ]);

            return 0;
        }

        $accessToken = $this->firestoreService->getAccessToken($credentials, self::MESSAGING_SCOPE);
        if (! $accessToken) {
            return 0;
        }

        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
        $statusValue = $order->status?->value ?? (string) $order->status;
        $title = "RESET • Order #{$order->number}";
        $body = $this->buildNotificationBody($order, $customMessage);
        $dataPayload = [
            'type' => 'order_status',
            'order_number' => (string) $order->number,
            'status' => $statusValue,
            'tracking_number' => (string) ($order->tracking_number ?? ''),
            'shipping_carrier' => (string) ($order->shipping_carrier ?? ''),
        ];

        $sentCount = 0;

        foreach ($tokens as $fcmToken) {
            try {
                $response = Http::withToken($accessToken)
                    ->acceptJson()
                    ->timeout((int) config('firebase.timeout_seconds', 10))
                    ->post($endpoint, [
                        'message' => [
                            'token' => (string) $fcmToken->token,
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                            ],
                            'data' => $dataPayload,
                            'android' => [
                                'priority' => 'high',
                            ],
                            'apns' => [
                                'payload' => [
                                    'aps' => [
                                        'sound' => 'default',
                                    ],
                                ],
                            ],
                        ],
                    ]);

                if ($response->successful()) {
                    $sentCount++;

                    continue;
                }

                if ($this->isUnregisteredResponse($response->status(), $response->json(), $response->body())) {
                    $fcmToken->delete();
                    Log::info('Pruned unregistered FCM token after FCM error response.', [
                        'fcm_token_id' => $fcmToken->id,
                        'user_id' => $order->user_id,
                    ]);

                    continue;
                }

                Log::warning('FCM notification delivery failed.', [
                    'order_number' => $order->number,
                    'fcm_token_id' => $fcmToken->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            } catch (Throwable $e) {
                Log::warning('FCM notification request exception: '.$e->getMessage(), [
                    'order_number' => $order->number,
                    'fcm_token_id' => $fcmToken->id,
                ]);
            }
        }

        return $sentCount;
    }

    private function buildNotificationBody(Order $order, ?string $customMessage): string
    {
        if ($customMessage !== null && trim($customMessage) !== '') {
            return trim($customMessage);
        }

        $status = $order->status instanceof OrderStatus
            ? $order->status
            : OrderStatus::tryFrom((string) $order->status);

        return match ($status) {
            OrderStatus::Paid => 'Your Bakong KHQR payment is confirmed! We are preparing your order at our Phnom Penh studio.',
            OrderStatus::Packed => 'Your RESET order is packed and ready for courier dispatch.',
            OrderStatus::Shipped => $this->buildShippedBody($order),
            OrderStatus::Delivered => 'Your order has been delivered. Thank you for choosing RESET!',
            OrderStatus::Cancelled => "Your order #{$order->number} has been cancelled.",
            OrderStatus::Expired => 'Your Bakong KHQR payment window expired. Open your order anytime to generate a fresh QR code.',
            OrderStatus::Refunded => "Your order #{$order->number} has been refunded.",
            default => 'Your order status has been updated to '.($status?->label() ?? ucfirst((string) $order->status)).'.',
        };
    }

    private function buildShippedBody(Order $order): string
    {
        $carrier = trim((string) ($order->shipping_carrier ?? ''));
        $tracking = trim((string) ($order->tracking_number ?? ''));

        if ($carrier !== '' && $tracking !== '') {
            return "Your order has shipped via {$carrier} (Tracking: {$tracking}).";
        }

        if ($tracking !== '') {
            return "Your order has shipped! Tracking: {$tracking}.";
        }

        if ($carrier !== '') {
            return "Your order has shipped via {$carrier}.";
        }

        return 'Your order is on the way!';
    }

    private function isUnregisteredResponse(int $httpStatus, mixed $json, string $rawBody): bool
    {
        if ($httpStatus === 404) {
            return true;
        }

        if (is_array($json)) {
            $errorStatus = strtoupper((string) ($json['error']['status'] ?? ''));
            if ($errorStatus === 'UNREGISTERED') {
                return true;
            }

            $details = $json['error']['details'] ?? [];
            if (is_array($details)) {
                foreach ($details as $detail) {
                    if (is_array($detail) && strtoupper((string) ($detail['errorCode'] ?? '')) === 'UNREGISTERED') {
                        return true;
                    }
                }
            }
        }

        return str_contains(strtoupper($rawBody), 'UNREGISTERED');
    }
}
