<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CartResource;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\ApiToken;
use App\Models\User;
use App\Services\CartService;
use App\Services\Firebase\FirebaseAuthTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Throwable;

class AuthController extends Controller
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly FirebaseAuthTokenVerifier $firebaseTokenVerifier
    ) {}

    public function register(Request $request): JsonResponse
    {
        if ($request->has('email')) {
            $request->merge([
                'email' => strtolower(trim((string) $request->input('email'))),
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'min:8', 'max:20'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'device_name' => ['nullable', 'string', 'max:100'],
            'firebase_id_token' => ['nullable', 'string'],
        ]);

        $firebaseClaims = $this->verifyOptionalFirebaseToken($request, $validated['email']);
        if ($firebaseClaims instanceof JsonResponse) {
            return $firebaseClaims;
        }

        if ($firebaseClaims !== null && User::where('firebase_uid', $firebaseClaims['uid'])->exists()) {
            return $this->validationErrorResponse('firebase_id_token', 'This Firebase account is already linked to another user.');
        }

        $user = User::create([
            'name' => trim((string) $validated['name']),
            'email' => $validated['email'],
            'firebase_uid' => $firebaseClaims['uid'] ?? null,
            'phone' => trim((string) $validated['phone']),
            'password' => Hash::make((string) $validated['password']),
            'role' => UserRole::Customer,
        ]);

        if (! empty($firebaseClaims['email_verified'])) {
            $user->forceFill(['email_verified_at' => now()])->save();
            $user = $user->fresh() ?? $user;
        }

        return $this->issueAuthResponse(
            $request,
            $user,
            isset($validated['device_name']) ? (string) $validated['device_name'] : null,
            201
        );
    }

    public function login(Request $request): JsonResponse
    {
        if ($request->has('email')) {
            $request->merge([
                'email' => strtolower(trim((string) $request->input('email'))),
            ]);
        }

        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'firebase_id_token' => ['nullable', 'string'],
        ]);

        $throttleKey = 'api-login:'.sha1($validated['email'].'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'success' => false,
                'message' => trans('auth.throttle', ['seconds' => $seconds, 'minutes' => (int) ceil($seconds / 60)]),
                'code' => 'RATE_LIMITED',
            ], 429);
        }

        $user = User::where('email', $validated['email'])->first();
        if (! $user || ! Hash::check((string) $validated['password'], (string) $user->password)) {
            RateLimiter::hit($throttleKey, 60);

            return $this->validationErrorResponse('email', trans('auth.failed'), trans('auth.failed'));
        }

        RateLimiter::clear($throttleKey);

        $firebaseClaims = $this->verifyOptionalFirebaseToken($request, $validated['email']);
        if ($firebaseClaims instanceof JsonResponse) {
            return $firebaseClaims;
        }

        if ($firebaseClaims !== null) {
            $firebaseUid = (string) $firebaseClaims['uid'];

            if ($user->firebase_uid !== null && $user->firebase_uid !== $firebaseUid) {
                return $this->validationErrorResponse('firebase_id_token', 'This account is already linked to a different Firebase UID.');
            }

            if (User::where('firebase_uid', $firebaseUid)->where('id', '!=', $user->id)->exists()) {
                return $this->validationErrorResponse('firebase_id_token', 'This Firebase account is already linked to another user.');
            }

            $dirty = false;
            if ($user->firebase_uid === null) {
                $user->firebase_uid = $firebaseUid;
                $dirty = true;
            }
            if (! empty($firebaseClaims['email_verified']) && $user->email_verified_at === null) {
                $user->email_verified_at = now();
                $dirty = true;
            }
            if ($dirty) {
                $user->save();
                $user = $user->fresh() ?? $user;
            }
        }

        return $this->issueAuthResponse(
            $request,
            $user,
            isset($validated['device_name']) ? (string) $validated['device_name'] : null
        );
    }

    public function firebaseLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_token' => ['required', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $throttleKey = 'api-firebase-login:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'success' => false,
                'message' => trans('auth.throttle', ['seconds' => $seconds, 'minutes' => (int) ceil($seconds / 60)]),
                'code' => 'RATE_LIMITED',
            ], 429);
        }

        try {
            $claims = $this->firebaseTokenVerifier->verify((string) $validated['id_token']);
        } catch (Throwable) {
            RateLimiter::hit($throttleKey, 60);

            return $this->invalidFirebaseTokenResponse();
        }

        RateLimiter::clear($throttleKey);

        $firebaseUid = (string) $claims['uid'];
        $tokenEmail = isset($claims['email']) && is_string($claims['email']) && $claims['email'] !== ''
            ? strtolower(trim($claims['email']))
            : null;
        $emailVerified = (bool) ($claims['email_verified'] ?? false);
        $requestedName = isset($validated['name']) ? trim((string) $validated['name']) : '';
        $tokenName = isset($claims['name']) && is_string($claims['name']) ? trim($claims['name']) : '';
        $requestedPhone = isset($validated['phone']) ? trim((string) $validated['phone']) : '';
        $tokenPhone = isset($claims['phone_number']) && is_string($claims['phone_number']) ? trim($claims['phone_number']) : '';
        $resolvedPhone = $requestedPhone !== '' ? $requestedPhone : ($tokenPhone !== '' ? $tokenPhone : null);

        $user = User::where('firebase_uid', $firebaseUid)->first();

        if (! $user && $tokenEmail !== null) {
            $existingUser = User::where('email', $tokenEmail)->first();

            if ($existingUser) {
                $isAdminOrStaff = in_array($existingUser->role, [UserRole::Admin, UserRole::Staff], true)
                    || in_array($existingUser->role?->value, ['admin', 'staff'], true);

                if ($isAdminOrStaff) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Admin and staff accounts cannot auto-link via Firebase login.',
                        'code' => 'FORBIDDEN',
                    ], 403);
                }

                if ($existingUser->firebase_uid !== null && $existingUser->firebase_uid !== $firebaseUid) {
                    return $this->invalidFirebaseTokenResponse('This email is already linked to a different Firebase account.');
                }

                $existingUser->firebase_uid = $firebaseUid;
                if ($emailVerified && $existingUser->email_verified_at === null) {
                    $existingUser->email_verified_at = now();
                }
                if (($existingUser->phone === null || trim((string) $existingUser->phone) === '') && $resolvedPhone !== null) {
                    $existingUser->phone = $resolvedPhone;
                }
                $existingUser->save();
                $user = $existingUser->fresh() ?? $existingUser;
            }
        }

        if (! $user) {
            $safeUid = strtolower(preg_replace('/[^a-zA-Z0-9._-]/', '', $firebaseUid) ?: 'user');
            $resolvedEmail = $tokenEmail ?? "{$safeUid}@firebase.reset.local";
            $resolvedName = $requestedName !== '' ? $requestedName : ($tokenName !== '' ? $tokenName : 'RESET Customer');

            $user = User::create([
                'name' => $resolvedName,
                'email' => $resolvedEmail,
                'firebase_uid' => $firebaseUid,
                'phone' => $resolvedPhone,
                'password' => Hash::make(Str::random(32)),
                'role' => UserRole::Customer,
            ]);

            if ($emailVerified) {
                $user->forceFill(['email_verified_at' => now()])->save();
                $user = $user->fresh() ?? $user;
            }
        }

        return $this->issueAuthResponse(
            $request,
            $user,
            isset($validated['device_name']) ? (string) $validated['device_name'] : null
        );
    }

    public function logout(Request $request): JsonResponse
    {
        $apiToken = $request->attributes->get('api_token');
        if ($apiToken instanceof ApiToken) {
            $apiToken->delete();
        }

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        if ($request->has('email')) {
            $request->merge([
                'email' => strtolower(trim((string) $request->input('email'))),
            ]);
        }

        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $status = Password::sendResetLink(['email' => $validated['email']]);

        return response()->json([
            'message' => __($status),
            'status' => $status,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => (new UserResource($request->user()))->resolve($request),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = $request->user();
        if (! Hash::check((string) $validated['current_password'], (string) $user->password)) {
            return response()->json([
                'success' => false,
                'message' => __('validation.current_password'),
                'code' => 'VALIDATION_ERROR',
                'errors' => [
                    'current_password' => [__('validation.current_password')],
                ],
            ], 422);
        }

        $user->update([
            'password' => Hash::make((string) $validated['password']),
        ]);

        return response()->json([
            'message' => 'Password updated successfully.',
        ]);
    }

    /**
     * @return array<string, mixed>|JsonResponse|null
     */
    private function verifyOptionalFirebaseToken(Request $request, string $submittedEmail): array|JsonResponse|null
    {
        $idToken = trim((string) $request->input('firebase_id_token', ''));
        if ($idToken === '') {
            return null;
        }

        try {
            $claims = $this->firebaseTokenVerifier->verify($idToken);
        } catch (Throwable) {
            return $this->invalidFirebaseTokenResponse();
        }

        $tokenEmail = strtolower(trim((string) ($claims['email'] ?? '')));
        if ($tokenEmail === '' || $tokenEmail !== $submittedEmail) {
            return $this->validationErrorResponse(
                'firebase_id_token',
                'The Firebase ID token email does not match the provided email address.'
            );
        }

        return $claims;
    }

    private function issueAuthResponse(Request $request, User $user, ?string $deviceName, int $status = 200): JsonResponse
    {
        $cartToken = $request->header('X-Cart-Token');
        $cart = $this->cartService->mergeGuestCartByToken(
            $user,
            is_string($cartToken) ? $cartToken : null
        );

        $issued = ApiToken::issueFor($user, $deviceName !== null && trim($deviceName) !== '' ? $deviceName : 'mobile-app');

        return response()->json([
            'token' => $issued['plainTextToken'],
            'token_type' => 'Bearer',
            'expires_at' => $issued['expiresAt']?->toIso8601String(),
            'user' => (new UserResource($user))->resolve($request),
            'cart' => (new CartResource($cart))->resolve($request),
        ], $status);
    }

    private function invalidFirebaseTokenResponse(string $message = 'Invalid or expired Firebase ID token.'): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'code' => 'INVALID_FIREBASE_TOKEN',
        ], 401);
    }

    private function validationErrorResponse(string $field, string $error, ?string $message = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message ?? $error,
            'code' => 'VALIDATION_ERROR',
            'errors' => [
                $field => [$error],
            ],
        ], 422);
    }
}
