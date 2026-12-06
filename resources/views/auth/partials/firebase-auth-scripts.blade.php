<script type="module">
    import { initializeApp, getApps } from 'https://www.gstatic.com/firebasejs/11.6.1/firebase-app.js';
    import {
        getAuth,
        GoogleAuthProvider,
        signInWithPopup,
        sendPasswordResetEmail
    } from 'https://www.gstatic.com/firebasejs/11.6.1/firebase-auth.js';

    const firebaseConfig = {
        apiKey: 'AIzaSyAl6uIP23GKZUdmuyZ_Pvkh9nN3GSUmrvQ',
        authDomain: 'reset-store-ecommerce.firebaseapp.com',
        projectId: 'reset-store-ecommerce',
        storageBucket: 'reset-store-ecommerce.firebasestorage.app',
        messagingSenderId: '380926366953',
        appId: '1:380926366953:web:662c985f0af96e3efe8c78',
    };

    const firebaseApp = getApps().length ? getApps()[0] : initializeApp(firebaseConfig);
    const firebaseAuth = getAuth(firebaseApp);

    const googleBtn = document.getElementById('google-signin-btn');
    const googleErr = document.getElementById('google-signin-error');

    if (googleBtn) {
        const defaultLabel = googleBtn.dataset.defaultLabel || googleBtn.innerText;
        googleBtn.addEventListener('click', async () => {
            if (googleErr) {
                googleErr.classList.add('hidden');
                googleErr.textContent = '';
            }
            googleBtn.disabled = true;
            googleBtn.classList.add('opacity-70', 'cursor-wait');
            try {
                const provider = new GoogleAuthProvider();
                provider.setCustomParameters({ prompt: 'select_account' });
                const credential = await signInWithPopup(firebaseAuth, provider);
                const idToken = await credential.user.getIdToken();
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
                    throw new Error(payload.message || @json(__('store.auth_google_signin_failed')));
                }

                window.location.assign(payload.redirect || '/');
            } catch (err) {
                const code = err?.code || '';
                if (code === 'auth/popup-closed-by-user' || code === 'auth/cancelled-popup-request') {
                    return;
                }
                if (googleErr) {
                    googleErr.textContent = err?.message && !String(err.message).includes('firebase')
                        ? err.message
                        : @json(__('store.auth_google_signin_failed'));
                    googleErr.classList.remove('hidden');
                }
            } finally {
                googleBtn.disabled = false;
                googleBtn.classList.remove('opacity-70', 'cursor-wait');
                const labelEl = googleBtn.querySelector('[data-google-label]');
                if (labelEl) {
                    labelEl.textContent = defaultLabel;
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
