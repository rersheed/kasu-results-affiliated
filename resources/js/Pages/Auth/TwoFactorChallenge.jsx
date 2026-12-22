import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import GuestLayout from '@/Layouts/GuestLayout';
import { Field, Input } from '@/Components/UI';

export default function TwoFactorChallenge() {
    const [recovery, setRecovery] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({ code: '', recovery_code: '' });
    const submit = (e) => {
        e.preventDefault();
        post(route('two-factor.verify'), { onError: () => reset('code', 'recovery_code') });
    };
    const toggle = () => { setRecovery(!recovery); reset(); };
    return (
        <GuestLayout>
            <Head title="Two-step login" />
            <h2 className="text-xl font-bold text-gray-900">{recovery ? 'Use a recovery code' : 'Enter the 6-digit code'}</h2>
            <p className="mb-6 mt-1 text-sm text-gray-500">
                {recovery
                    ? 'Enter one of the recovery codes you saved when you set up two-step login. Each code works once.'
                    : 'Open your authenticator app and enter the code shown for this account.'}
            </p>
            <form onSubmit={submit} className="space-y-4">
                {recovery ? (
                    <Field label="Recovery code" error={errors.recovery_code}>
                        <Input autoComplete="off" value={data.recovery_code} onChange={(e) => setData('recovery_code', e.target.value)} autoFocus className="font-mono" />
                    </Field>
                ) : (
                    <Field label="Code" error={errors.code}>
                        <Input inputMode="numeric" autoComplete="one-time-code" maxLength={8} value={data.code} onChange={(e) => setData('code', e.target.value)} autoFocus className="text-center font-mono text-lg tracking-[0.4em]" />
                    </Field>
                )}
                <button className="btn-primary w-full py-2.5" disabled={processing}>Continue</button>
                <div className="flex justify-between text-sm">
                    <button type="button" className="text-brand-700 hover:underline" onClick={toggle}>{recovery ? 'Use the app code' : 'Lost your phone? Use a recovery code'}</button>
                    <button type="button" className="text-gray-500 hover:underline" onClick={() => router.post(route('logout'))}>Log out</button>
                </div>
            </form>
        </GuestLayout>
    );
}
