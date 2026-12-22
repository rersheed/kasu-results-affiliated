import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import GuestLayout from '@/Layouts/GuestLayout';

export default function TwoFactorRecoveryCodes({ codes }) {
    const [copied, setCopied] = useState(false);
    const copy = () => navigator.clipboard?.writeText(codes.join('\n')).then(() => setCopied(true));
    return (
        <GuestLayout>
            <Head title="Recovery codes" />
            <h2 className="text-xl font-bold text-gray-900">Save your recovery codes</h2>
            <p className="mt-1 text-sm text-gray-500">
                If you lose your phone, each of these codes lets you sign in once. They are shown <b>only now</b>.
                Print them or keep them somewhere safe, away from your phone.
            </p>
            <ul className="mt-5 grid grid-cols-2 gap-2 rounded-lg bg-gray-50 p-4 font-mono text-sm font-semibold text-gray-800">
                {codes.map((c) => <li key={c} className="select-all">{c}</li>)}
            </ul>
            <div className="mt-4 flex gap-2">
                <button type="button" className="btn-secondary flex-1" onClick={copy}>{copied ? 'Copied' : 'Copy'}</button>
                <button type="button" className="btn-secondary flex-1" onClick={() => window.print()}>Print</button>
            </div>
            <Link href={route('dashboard')} className="btn-primary mt-4 w-full py-2.5">I have saved them, continue</Link>
        </GuestLayout>
    );
}
