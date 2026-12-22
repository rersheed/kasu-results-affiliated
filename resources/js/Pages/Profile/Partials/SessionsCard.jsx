import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { ComputerDesktopIcon } from '@heroicons/react/24/outline';
import { Field, FormModal, Input } from '@/Components/UI';

export default function SessionsCard({ sessions }) {
    const [open, setOpen] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({ password: '' });
    const submit = (e) => {
        e.preventDefault();
        post(route('profile.logout-others'), { preserveScroll: true, onSuccess: () => { setOpen(false); reset(); }, onError: () => reset('password') });
    };
    return (
        <section>
            <h2 className="text-lg font-medium text-gray-900">Where you are signed in</h2>
            <p className="mt-1 text-sm text-gray-600">If you see a device you do not know, log out other devices and change your password.</p>
            <ul className="mt-4 divide-y divide-gray-100">
                {sessions.length === 0 && <li className="py-2 text-sm text-gray-500">No session list is available.</li>}
                {sessions.map((s) => (
                    <li key={s.id} className="flex items-center gap-3 py-2.5 text-sm">
                        <ComputerDesktopIcon className="h-6 w-6 flex-none text-gray-400" />
                        <div className="min-w-0 flex-1">
                            <div className="font-medium text-gray-800">{s.device}</div>
                            <div className="text-xs text-gray-500">{s.ip || 'Unknown IP'} · {s.current ? <span className="font-semibold text-brand-700">This device</span> : `Last active ${s.last_active}`}</div>
                        </div>
                    </li>
                ))}
            </ul>
            <button className="btn-secondary mt-3" onClick={() => setOpen(true)}>Log out other devices</button>
            <FormModal show={open} onClose={() => setOpen(false)} title="Log out other devices" maxWidth="md"
                footer={<><button type="button" className="btn-secondary" onClick={() => setOpen(false)}>Cancel</button><button className="btn-primary" form="logout-others" disabled={processing || !data.password}>Log out other devices</button></>}>
                <form id="logout-others" onSubmit={submit}>
                    <p className="mb-3 text-sm text-gray-600">Enter your current password. Every other browser signed in to your account will be logged out.</p>
                    <Field label="Current password" error={errors.password}><Input type="password" autoComplete="current-password" value={data.password} onChange={(e) => setData('password', e.target.value)} autoFocus /></Field>
                </form>
            </FormModal>
        </section>
    );
}
