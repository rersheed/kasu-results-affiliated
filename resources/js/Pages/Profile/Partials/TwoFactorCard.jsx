import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmModal } from '@/Components/UI';

export default function TwoFactorCard({ twoFactor }) {
    const [ask, setAsk] = useState(null); // 'disable' | 'regenerate'
    const go = () => {
        const done = { preserveScroll: true, onFinish: () => setAsk(null) };
        if (ask === 'disable') router.delete(route('two-factor.disable'), done);
        else router.post(route('two-factor.regenerate'), {}, done);
    };
    return (
        <section>
            <h2 className="text-lg font-medium text-gray-900">Two-step login</h2>
            <p className="mt-1 text-sm text-gray-600">
                A 6-digit code from Google Authenticator or Microsoft Authenticator, asked after your password.
                {twoFactor.required && ' It is required for your role.'}
            </p>
            {twoFactor.enabled ? (
                <div className="mt-4 space-y-3 text-sm">
                    <p className="font-medium text-brand-700">On{twoFactor.confirmed_at ? ` since ${twoFactor.confirmed_at}` : ''}.</p>
                    <p className={twoFactor.recovery_left <= 2 ? 'text-red-600' : 'text-gray-600'}>{twoFactor.recovery_left} unused recovery {twoFactor.recovery_left === 1 ? 'code' : 'codes'} left.</p>
                    <div className="flex flex-wrap gap-2">
                        <button className="btn-secondary" onClick={() => setAsk('regenerate')}>New recovery codes</button>
                        {!twoFactor.required && <button className="btn-secondary text-red-600" onClick={() => setAsk('disable')}>Turn off</button>}
                    </div>
                </div>
            ) : (
                <div className="mt-4 space-y-3 text-sm">
                    <p className="text-gray-600">Off.</p>
                    <Link href={route('two-factor.setup')} className="btn-primary">Turn on two-step login</Link>
                </div>
            )}
            <ConfirmModal show={!!ask} onClose={() => setAsk(null)} onConfirm={go}
                title={ask === 'disable' ? 'Turn off two-step login?' : 'Make new recovery codes?'}
                confirmLabel={ask === 'disable' ? 'Turn off' : 'Make new codes'} tone={ask === 'disable' ? 'danger' : 'primary'}>
                {ask === 'disable' ? 'You will sign in with your password only.' : 'Your old recovery codes will stop working.'}
            </ConfirmModal>
        </section>
    );
}
