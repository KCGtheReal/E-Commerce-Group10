<?php

declare(strict_types=1);

namespace App\Services\Firebase;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class FirebaseCustomerResolver
{
    /**
     * Resolve, link, or create a Customer user from verified Firebase ID token claims.
     *
     * @param  array<string, mixed>  $claims
     * @return array{
     *     user?: User,
     *     error_status?: int,
     *     error_code?: string,
     *     error_message?: string
     * }
     */
    public function resolveFromClaims(
        array $claims,
        ?string $requestedName = null,
        ?string $requestedPhone = null
    ): array {
        $firebaseUid = (string) $claims['uid'];
        $tokenEmail = isset($claims['email']) && is_string($claims['email']) && $claims['email'] !== ''
            ? strtolower(trim($claims['email']))
            : null;
        $emailVerified = (bool) ($claims['email_verified'] ?? false);
        $cleanName = $requestedName !== null ? trim($requestedName) : '';
        $tokenName = isset($claims['name']) && is_string($claims['name']) ? trim($claims['name']) : '';
        $cleanPhone = $requestedPhone !== null ? trim($requestedPhone) : '';
        $tokenPhone = isset($claims['phone_number']) && is_string($claims['phone_number'])
            ? trim($claims['phone_number'])
            : '';
        $resolvedPhone = $cleanPhone !== '' ? $cleanPhone : ($tokenPhone !== '' ? $tokenPhone : null);

        $user = User::where('firebase_uid', $firebaseUid)->first();

        if (! $user && $tokenEmail !== null) {
            $existingUser = User::where('email', $tokenEmail)->first();

            if ($existingUser) {
                $isAdminOrStaff = in_array($existingUser->role, [UserRole::Admin, UserRole::Staff], true)
                    || in_array($existingUser->role?->value, ['admin', 'staff'], true);

                if ($isAdminOrStaff) {
                    return [
                        'error_status' => 403,
                        'error_code' => 'FORBIDDEN',
                        'error_message' => 'Admin and staff accounts cannot auto-link via Firebase login.',
                    ];
                }

                if ($existingUser->firebase_uid !== null && $existingUser->firebase_uid !== $firebaseUid) {
                    return [
                        'error_status' => 401,
                        'error_code' => 'INVALID_FIREBASE_TOKEN',
                        'error_message' => 'This email is already linked to a different Firebase account.',
                    ];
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
            $resolvedName = $cleanName !== '' ? $cleanName : ($tokenName !== '' ? $tokenName : 'RESET Customer');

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

        return ['user' => $user];
    }
}
