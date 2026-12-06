<script type="module">
    import { initializeApp, getApps } from 'https://www.gstatic.com/firebasejs/11.6.1/firebase-app.js';
    import {
        getAuth,
        getRedirectResult,
        GoogleAuthProvider,
        sendPasswordResetEmail,
        signInWithPopup,
        signInWithRedirect
    } from 'https://www.gstatic.com/firebasejs/11.6.1/firebase-auth.js';

    const sameOriginAuthHosts = ['e-commerce-clothing-gray.vercel.app'];
    const resolvedAuthDomain = sameOriginAuthHosts.includes(window.location.hostname)
        ? window.location.host
        : 'reset-store-ecommerce.firebaseapp.com';

    const firebaseConfig = {
        apiKey: 'AIzaSyAl6uIP23GKZUdmuyZ_Pvkh9nN3GSUmrvQ',
        authDomain: resolvedAuthDomain,
        projectId: 'reset-store-ecommerce',
        storageBucket: 'reset-store-ecommerce.firebasestorage.app',
        messagingSenderId: '380926366953',
        appId: '1:380926366953:web:662c985f0af96e3efe8c78',
    };

    const firebaseApp = getApps().length ? getApps()[0] : initializeApp(firebaseConfig);
    const firebaseAuth = getAuth(firebaseApp);

    const googleBtn = document.getElementById('google-signin-btn');
    const googleErr = document.getElementById('google-signin-error');
    const REDIRECT_PENDING_KEY = 'reset_google_redirect_pending';

    const authMessages = {
        failed: @json(__('store.auth_google_signin_failed')),
        redirecting: @json(__('store.auth_google_redirecting')),
        popupBlocked: @json(__('store.auth_google_popup_blocked')),
        unauthorizedDomain: @json(__('store.auth_google_unauthorized_domain')),
        networkError: @json(__('store.auth_google_network_error')),
    };

    function createGoogleProvider() {
        const provider = new GoogleAuthProvider();
        provider.setCustomParameters({ prompt: 'select_account' });
        return provider;
    }

    function showGoogleError(message) {
        if (!googleErr) {
            return;
        }
        googleErr.textContent = message;
        googleErr.classList.remove('hidden');
    }

    function clearGoogleError() {
        if (!googleErr) {
            return;
        }
        googleErr.classList.add('hidden');
        googleErr.textContent = '';
    }

    function formatGoogleAuthError(err) {
        const code = err?.code || '';
        const errorMap = {
            'auth/popup-blocked': authMessages.popupBlocked,
            'auth/operation-not-supported-in-this-environment': authMessages.popupBlocked,
            'auth/unauthorized-domain': authMessages.unauthorizedDomain,
            'auth/network-request-failed': authMessages.networkError,
        };
        if (errorMap[code]) {
            return errorMap[code];
        }
        const rawMessage = String(err?.message || '');
        if (rawMessage && !/firebase|auth\//i.test(rawMessage)) {
            return rawMessage;
        }
        return authMessages.failed;
    }

    function setGoogleButtonBusy(busy, labelOverride = null) {
        if (!googleBtn) {
            return;
        }
        const defaultLabel = googleBtn.dataset.defaultLabel || authMessages.failed;
        googleBtn.disabled = busy;
        googleBtn.classList.toggle('opacity-70', busy);
        googleBtn.classList.toggle('cursor-wait', busy);
        const labelEl = googleBtn.querySelector('[data-google-label]');
        if (labelEl) {
            labelEl.textContent = busy && labelOverride ? labelOverride : defaultLabel;
        }
    }

    function markRedirectPending() {
        try {
            window.sessionStorage.setItem(REDIRECT_PENDING_KEY, '1');
        } catch {
            // Storage may be restricted in private webviews.
        }
    }

    function consumeRedirectPending() {
        try {
            const pending = window.sessionStorage.getItem(REDIRECT_PENDING_KEY) === '1';
            window.sessionStorage.removeItem(REDIRECT_PENDING_KEY);
            return pending;
        } catch {
            return false;
        }
    }

    async function completeFirebaseSessionLogin(firebaseUser) {
        const idToken = await firebaseUser.getIdToken();
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        const res = await fetch(@json(route('auth.firebase-login')), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({ id_token: idToken }),
        });

        const payload = await res.json().catch(() => ({}));
        if (!res.ok) {
            throw new Error(payload.message || authMessages.failed);
        }

        window.location.assign(payload.redirect || '/');
    }

    async function startRedirectFallback(provider) {
        markRedirectPending();
        setGoogleButtonBusy(true, authMessages.redirecting);
        await signInWithRedirect(firebaseAuth, provider);
    }

    if (googleBtn) {
        let userInitiatedFlow = false;

        // Warm up Firebase's active popup/redirect resolver on page load so clicks open popups immediately within user gesture.
        if (typeof firebaseAuth?._popupRedirectResolver?._initialize === 'function') {
            Promise.resolve(firebaseAuth._popupRedirectResolver._initialize(firebaseAuth)).catch(() => null);
        }

        window.addEventListener('pageshow', () => {
            userInitiatedFlow = false;
            setGoogleButtonBusy(false);
        });

        (async () => {
            try {
                const redirectCredential = await getRedirectResult(firebaseAuth);
                const hadPendingRedirect = consumeRedirectPending();

                if (redirectCredential?.user) {
                    setGoogleButtonBusy(true, authMessages.redirecting);
                    await completeFirebaseSessionLogin(redirectCredential.user);
                    return;
                }

                if (hadPendingRedirect && !userInitiatedFlow) {
                    showGoogleError(authMessages.popupBlocked);
                }
            } catch (err) {
                consumeRedirectPending();
                if (!userInitiatedFlow) {
                    showGoogleError(formatGoogleAuthError(err));
                }
            } finally {
                if (!userInitiatedFlow) {
                    setGoogleButtonBusy(false);
                }
            }
        })();

        googleBtn.addEventListener('click', async () => {
            userInitiatedFlow = true;
            clearGoogleError();
            setGoogleButtonBusy(true);
            let navigatingToRedirect = false;

            const provider = createGoogleProvider();
            try {
                const credential = await signInWithPopup(firebaseAuth, provider);
                await completeFirebaseSessionLogin(credential.user);
            } catch (err) {
                const code = err?.code || '';
                if (code === 'auth/popup-closed-by-user' || code === 'auth/cancelled-popup-request') {
                    return;
                }
                if (code === 'auth/popup-blocked' || code === 'auth/operation-not-supported-in-this-environment') {
                    try {
                        navigatingToRedirect = true;
                        await startRedirectFallback(provider);
                        return;
                    } catch (redirectErr) {
                        navigatingToRedirect = false;
                        consumeRedirectPending();
                        showGoogleError(formatGoogleAuthError(redirectErr));
                        return;
                    }
                }
                showGoogleError(formatGoogleAuthError(err));
            } finally {
                if (!navigatingToRedirect) {
                    setGoogleButtonBusy(false);
                }
            }
        });
    }

    const forgotForm = document.getElementById('forgot-password-form');
    if (forgotForm) {
        let submittingAfterFirebase = false;
        forgotForm.addEventListener('submit', async (event) => {
            if (submittingAfterFirebase) {
                return;
            }
            const emailInput = forgotForm.querySelector('input[name="email"]');
            const email = (emailInput?.value || '').trim();
            if (!email) {
                return;
            }
            event.preventDefault();
            submittingAfterFirebase = true;
            try {
                await Promise.race([
                    sendPasswordResetEmail(firebaseAuth, email).catch(() => null),
                    new Promise((resolve) => setTimeout(resolve, 1500)),
                ]);
            } finally {
                forgotForm.submit();
            }
        });
    }
</script>
