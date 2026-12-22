import { Head, router, useForm } from '@inertiajs/react';
import GuestLayout from '@/Layouts/GuestLayout';
import { Field, Input } from '@/Components/UI';

export default function ForcePassword() {
    const { data, setData, put, processing, errors } = useForm({ password: '', password_confirmation: '' });
    return (
        <GuestLayout>
            <Head title="Change password" />
            <h2 className="text-xl font-bold text-gray-900">Choose your own password</h2>
            <p className="mb-6 mt-1 text-sm text-gray-500">You signed in with a temporary password. Set a new one to continue.</p>
            <form onSubmit={(e) => { e.preventDefault(); put(route('password.force.update')); }} className="space-y-4">
                <Field label="New password" error={errors.password} hint="At least 10 characters, with letters and numbers"><Input type="password" value={data.password} onChange={(e) => setData('password', e.target.value)} autoFocus /></Field>
                <Field label="Confirm new password"><Input type="password" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} /></Field>
                <button className="btn-primary w-full py-2.5" disabled={processing}>Save and continue</button>
                <button type="button" className="w-full text-center text-sm text-gray-500 hover:underline" onClick={() => router.post(route('logout'))}>Log out</button>
            </form>
        </GuestLayout>
    );
}
