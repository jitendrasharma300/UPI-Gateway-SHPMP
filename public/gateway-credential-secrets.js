// API secret values are returned only by an authenticated, OTP-verified POST.
// Never put them in data attributes, storage, URLs, logs or page source.
(() => {
    'use strict';

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!csrf) return;

    async function post(url, payload) {
        const response = await fetch(url, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(payload),
        });
        if (response.status === 401 || response.status === 419) throw new Error('Your session expired. Sign in again.');
        if (response.status === 403) throw new Error('Credential access is not allowed.');
        if (response.status === 429) throw new Error('Too many requests. Wait before trying again.');
        if (response.status === 422) {
            const data = await response.json();
            const message = data?.errors?.reveal?.[0] || data?.errors?.otp?.[0] || data?.errors?.challenge_id?.[0];
            throw new Error(typeof message === 'string' ? message : 'Verification failed. Please try again.');
        }
        if (!response.ok) throw new Error('Credential verification is unavailable. Please try again.');
        return response.json();
    }

    const cards = [...document.querySelectorAll('[data-api-secret-reveal]')];
    const controls = [];
    for (const card of cards) {
        const secret = card.querySelector('[data-secret-value]');
        const show = card.querySelector('[data-secret-show]');
        const copy = card.querySelector('[data-secret-copy]');
        const copyLabel = card.querySelector('[data-secret-copy-label]');
        const form = card.querySelector('[data-secret-otp-form]');
        const otp = card.querySelector('[data-secret-otp]');
        const verify = card.querySelector('[data-secret-verify]');
        const cancel = card.querySelector('[data-secret-cancel]');
        const status = card.querySelector('[data-secret-status]');
        if (!secret || !show || !copy || !form || !otp || !verify || !cancel || !status) continue;

        const available = !show.disabled;
        let challenge = null;
        let state = 'hidden';
        let generation = 0;
        let timer = null;
        let deadline = 0;

        function reset(message = '') {
            generation++;
            clearTimeout(timer);
            timer = null;
            deadline = 0;
            challenge = null;
            state = 'hidden';
            secret.value = '';
            secret.type = 'password';
            otp.value = '';
            form.hidden = true;
            show.textContent = 'Show Secret';
            show.disabled = !available;
            copy.disabled = true;
            verify.disabled = false;
            if (copyLabel) copyLabel.textContent = 'Copy Secret';
            status.textContent = message;
        }

        function hideOnLeave() {
            if (state === 'revealed' || state === 'verifying') reset('Secret hidden. Verify again to reveal.');
        }
        controls.push({ reset, hideOnLeave });
        reset();

        show.addEventListener('click', async () => {
            if (!available || state === 'sending' || state === 'verifying') return;
            if (state === 'revealed') { reset('Secret hidden.'); return; }
            // Do not leave another credential's secret displayed.
            for (const control of controls) control.hideOnLeave();
            const previous = challenge;
            const operation = ++generation;
            state = 'sending';
            show.disabled = true;
            verify.disabled = true;
            status.textContent = 'Sending verification code…';
            try {
                const result = await post(card.dataset.requestUrl, {});
                if (operation !== generation) return;
                if (!/^[a-f0-9]{32}$/.test(result.challenge_id || '')) throw new Error('Invalid verification response.');
                challenge = result.challenge_id;
                otp.value = '';
                state = 'pending';
                form.hidden = false;
                show.textContent = 'Resend Code';
                status.textContent = 'Code sent to your registered email. Enter it within 5 minutes.';
                otp.focus();
            } catch (error) {
                if (operation !== generation) return;
                challenge = previous;
                state = previous ? 'pending' : 'hidden';
                show.textContent = previous ? 'Resend Code' : 'Show Secret';
                status.textContent = error instanceof Error ? error.message : 'Could not send the code.';
            } finally {
                if (operation === generation) {
                    show.disabled = false;
                    verify.disabled = false;
                }
            }
        });

        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (state !== 'pending' || !challenge || !/^[0-9]{6}$/.test(otp.value)) {
                status.textContent = 'Enter the six-digit email verification code.';
                return;
            }
            const operation = ++generation;
            state = 'verifying';
            show.disabled = true;
            verify.disabled = true;
            status.textContent = 'Verifying code…';
            const code = otp.value;
            otp.value = '';
            try {
                const result = await post(card.dataset.verifyUrl, { challenge_id: challenge, otp: code });
                if (operation !== generation) return;
                if (document.hidden) { reset('Secret hidden. Verify again to reveal.'); return; }
                if (typeof result.secret !== 'string' || !result.secret || result.display_seconds !== 60) {
                    reset('Unexpected verification response. Request a new code.');
                    return;
                }
                for (const control of controls) if (control.reset !== reset) control.hideOnLeave();
                challenge = null;
                form.hidden = true;
                state = 'revealed';
                secret.type = 'text';
                secret.value = result.secret;
                show.textContent = 'Hide Secret';
                copy.disabled = false;
                deadline = Date.now() + 60000;
                status.textContent = 'Verified. Copy the secret now; it hides in 60 seconds.';
                timer = setTimeout(() => reset('Secret hidden automatically. Verify again to reveal.'), 60000);
            } catch (error) {
                if (operation !== generation) return;
                state = 'pending';
                status.textContent = error instanceof Error ? error.message : 'Verification failed.';
                otp.focus();
            } finally {
                if (operation === generation) {
                    show.disabled = false;
                    verify.disabled = false;
                }
            }
        });

        cancel.addEventListener('click', () => reset('Verification cancelled on this page.'));
        copy.addEventListener('click', async () => {
            if (state !== 'revealed' || Date.now() >= deadline || !secret.value) {
                reset('Secret hidden. Verify again to copy.');
                return;
            }
            const operation = generation;
            try {
                await navigator.clipboard.writeText(secret.value);
                if (operation === generation) {
                    if (copyLabel) copyLabel.textContent = 'Copied!';
                    status.textContent = 'Secret copied. Store it securely; it will still hide automatically.';
                }
            } catch {
                if (operation === generation) {
                    secret.focus();
                    secret.select();
                    status.textContent = 'Clipboard access unavailable. Press Ctrl+C to copy the selected secret.';
                }
            }
        });
    }

    // Hide if the tab becomes inactive, and wipe on navigation/back-forward restore.
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) controls.forEach(control => control.hideOnLeave());
    });
    window.addEventListener('pagehide', () => controls.forEach(control => control.reset()));
    window.addEventListener('pageshow', event => {
        if (event.persisted) controls.forEach(control => control.reset());
    });
})();
