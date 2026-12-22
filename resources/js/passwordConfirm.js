import { router } from '@inertiajs/react';

/*
 * Password confirmation before sensitive actions (approve results, settings, users, ...).
 * The server answers such an action with a "confirm_password" error when the password was not
 * confirmed in the last 15 minutes. The layout then opens a password modal and, once the password
 * is confirmed, repeats the same request with the same callbacks, so the action continues.
 */

let lastVisit = null;
let listener = null;

// Remember the last non-GET visit (with its callbacks) so it can be repeated after confirming.
router.on('before', (event) => {
    const v = event.detail.visit;
    if (v.method !== 'get' && !v.prefetch) lastVisit = v;
});

/** Was this response a request to confirm the password? (Works with named error bags too.) */
export function needsConfirmation(errors) {
    if (!errors) return false;
    if (errors.confirm_password) return true;
    return Object.values(errors).some((bag) => bag && typeof bag === 'object' && bag.confirm_password);
}

export function takeLastVisit() {
    const v = lastVisit;
    lastVisit = null;
    return v;
}

/** Repeat a visit that was stopped for password confirmation, with the original options and callbacks. */
export function replay(v) {
    if (!v) return;
    router.visit(v.url, {
        method: v.method,
        data: v.data,
        headers: v.headers,
        preserveScroll: v.preserveScroll,
        preserveState: v.preserveState,
        replace: v.replace,
        only: v.only,
        except: v.except,
        errorBag: v.errorBag,
        forceFormData: v.forceFormData,
        queryStringArrayFormat: v.queryStringArrayFormat,
        onStart: v.onStart,
        onProgress: v.onProgress,
        onFinish: v.onFinish,
        onSuccess: v.onSuccess,
        onError: v.onError,
        onCancel: v.onCancel,
    });
}

/** The layout registers the modal here. */
export function onPasswordConfirmRequest(fn) {
    listener = fn;
    return () => {
        if (listener === fn) listener = null;
    };
}

/** Ask for the password now (e.g. before a download link). Resolves once confirmed. */
export function confirmPassword() {
    return new Promise((resolve, reject) => {
        if (!listener) return reject(new Error('No password modal'));
        listener({ resolve, reject });
    });
}
