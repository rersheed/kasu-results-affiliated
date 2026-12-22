import { Head, Link, router, useForm } from '@inertiajs/react';
import GuestLayout from '@/Layouts/GuestLayout';
import { Field, Input } from '@/Components/UI';

export default function TwoFactorSetup({ qr, secret, required }) {
    const { data, setData, post, processing, errors } = useForm({ code: '' });
    return (
        <GuestLayout>
            <Head title="Set up two-step login" />
            <h2 className="text-xl font-bold text-gray-900">Set up two-step login</h2>
            <p className="mt-1 text-sm text-gray-500">
                {required ? 'Your role requires two-step login. ' : ''}
                Each time you sign in you will also enter a 6-digit code from an app on your phone.
            </p>
            <ol className="mt-5 list-decimal space-y-2 pl-5 text-sm text-gray-700">
                <li>Install <b>Google Authenticator</b> or <b>Microsoft Authenticator</b> on your phone.</li>
                <li>In the app, add an account and scan this code.</li>
            </ol>
            <div className="mt-4 flex justify-center">
                <img src={qr} alt="QR code for your authenticator app" className="h-48 w-48 rounded-lg border border-gray-200 bg-white p-2" />
            </div>
            <p className="mt-3 text-center text-xs text-gray-500">Cannot scan? Type this key instead:</p>
            <p className="mt-1 select-all break-all text-center font-mono text-sm font-semibold tracking-wider text-gray-800">{secret}</p>
            <form onSubmit={(e) => { e.preventDefault(); post(route('two-factor.confirm')); }} className="mt-6 space-y-4">
                <Field label="3. Enter the 6-digit code the app shows" error={errors.code}>
                    <Input inputMode="numeric" autoComplete="one-time-code" maxLength={8} value={data.code} onChange={(e) => setData('code', e.target.value)} autoFocus className="text-center font-mono text-lg tracking-[0.4em]" />
                </Field>
                <button className="btn-primary w-full py-2.5" disabled={processing || data.code.length < 6}>Turn on two-step login</button>
                {required
                    ? <button type="button" className="w-full text-center text-sm text-gray-500 hover:underline" onClick={() => router.post(route('logout'))}>Log out</button>
                    : <Link href={route('profile.edit')} className="block w-full text-center text-sm text-gray-500 hover:underline">Cancel</Link>}
            </form>
        </GuestLayout>
    );
}
