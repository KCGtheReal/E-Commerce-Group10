<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\CartService;
use App\Services\Firebase\FirebaseAuthTokenVerifier;
use App\Services\Firebase\FirebaseCustomerResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Throwable;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(Request $request): View
    {
        if (! session()->has('url.intended') && url()->previous() && ! str_contains(url()->previous(), '/login') && ! str_contains(url()->previous(), '/register')) {
            session()->put('url.intended', url()->previous());
        }

        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        if (Auth::user()?->isCustomer()) {
            Auth::guard('admin')->logout();
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Sign in or register a customer session via a verified Firebase ID token (e.g. Google Sign-In).
     */
    public function firebaseWebLogin(
        Request $request,
        FirebaseAuthTokenVerifier $verifier,
        FirebaseCustomerResolver $resolver,
        CartService $cartService
    ): JsonResponse {
        $validated = $request->validate([
            'id_token' => ['required', 'string'],
        ]);

        $throttleKey = 'web-firebase-login:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'message' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => (int) ceil($seconds / 60),
                ]),
            ], 429);
        }

        try {
            $claims = $verifier->verify((string) $validated['id_token']);
        } catch (Throwable) {
            RateLimiter::hit($throttleKey, 60);

            return response()->json([
                'message' => __('store.auth_google_signin_failed'),
            ], 401);
        }

        RateLimiter::clear($throttleKey);

        $resolved = $resolver->resolveFromClaims($claims);
        if (! isset($resolved['user'])) {
            return response()->json([
                'message' => $resolved['error_message'] ?? __('store.auth_google_signin_failed'),
            ], $resolved['error_status'] ?? 401);
        }

        $user = $resolved['user'];
        $cartService->mergeGuestCartToUser($user);

        Auth::guard('web')->login($user, true);
        $request->session()->regenerate();

        if ($user->isCustomer()) {
            Auth::guard('admin')->logout();
        }

        return response()->json([
            'redirect' => redirect()->intended(route('dashboard', absolute: false))->getTargetUrl(),
        ]);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        Auth::guard('admin')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
