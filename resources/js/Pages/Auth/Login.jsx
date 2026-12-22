import { Head, Link, useForm } from '@inertiajs/react';
import GuestLayout from '@/Layouts/GuestLayout';
import { Field, Input } from '@/Components/UI';

export default function Login({ status, canResetPassword }) {
    const { data, setData, post, processing, errors, reset } = useForm({ email: '', password: '', remember: false });
    const submit = (e) => { e.preventDefault(); post(route('login'), { onFinish: () => reset('password') }); };
    return (
        <GuestLayout>
            <Head title="Log in" />
            <h2 className="text-xl font-bold text-gray-900">Sign in</h2>
            <p className="mb-6 mt-1 text-sm text-gray-500">Use the login KASU sent to you.</p>
            {status && <div className="mb-4 text-sm font-medium text-green-600">{status}</div>}
            <form onSubmit={submit} className="space-y-4">
                <Field label="Email" error={errors.email}><Input type="email" value={data.email} autoComplete="username" autoFocus onChange={(e) => setData('email', e.target.value)} /></Field>
                <Field label="Password" error={errors.password}><Input type="password" value={data.password} autoComplete="current-password" onChange={(e) => setData('password', e.target.value)} /></Field>
                <div className="flex items-center justify-between">
                    <label className="flex items-center gap-2 text-sm text-gray-600"><input type="checkbox" className="rounded text-brand-600" checked={data.remember} onChange={(e) => setData('remember', e.target.checked)} /> Remember me</label>
                    {canResetPassword && <Link href={route('password.request')} className="text-sm font-semibold text-brand-700 hover:underline">Forgot password?</Link>}
                </div>
                <button className="btn-primary w-full py-2.5" disabled={processing}>Sign in</button>
            </form>
        </GuestLayout>
    );
}
