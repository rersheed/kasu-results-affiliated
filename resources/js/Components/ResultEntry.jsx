import { router } from '@inertiajs/react';
import { useState } from 'react';
import { LockClosedIcon, LockOpenIcon } from '@heroicons/react/24/outline';
import { Field, FormModal, Input } from '@/Components/UI';

/** Enabled (green) or Blocked (grey) result entry for the chosen session. */
export function EntryBadge({ entry }) {
    if (!entry) return null;
    return entry.enabled
        ? <span className="inline-flex items-center gap-1 rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-700"><LockOpenIcon className="h-3.5 w-3.5" /> Enabled</span>
        : <span className="inline-flex items-center gap-1 rounded-full bg-gray-200 px-2.5 py-0.5 text-xs font-semibold text-gray-700" title={entry.note || ''}><LockClosedIcon className="h-3.5 w-3.5" /> Blocked</span>;
}

/** Enable or block result entry for some schools; blocking takes an optional reason shown to the school. */
export function EntryModal({ target, session, onClose }) {
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    if (!target) return null;
    const names = target.schools.map((s) => s.code).join(', ');
    const send = () => {
        setBusy(true);
        router.post(route('admin.result-entry.update'), { school_ids: target.schools.map((s) => s.id), session_id: session.id, enabled: target.enabled, note }, {
            preserveScroll: true, onSuccess: () => { setNote(''); onClose(true); }, onFinish: () => setBusy(false),
        });
    };
    return (
        <FormModal show onClose={() => onClose(false)} title={`${target.enabled ? 'Enable' : 'Block'} result entry for ${session.name}`} maxWidth="lg"
            footer={<><button className="btn-secondary" onClick={() => onClose(false)}>Cancel</button><button className={target.enabled ? 'btn-primary' : 'btn-danger'} disabled={busy} onClick={send}>{target.enabled ? 'Enable' : 'Block'} {target.schools.length > 1 ? `${target.schools.length} colleges` : names}</button></>}>
            <div className="space-y-4 text-sm text-gray-700">
                <p>{target.enabled
                    ? <>Colleges: <b>{names}</b>. They can enter, upload and submit scores for {session.name} again, continuing from where they stopped.</>
                    : <>Colleges: <b>{names}</b>. They can still sign in, view results and register students, but nobody at these colleges can enter, upload or submit scores for {session.name}. Nothing is deleted.</>}</p>
                <Field label={target.enabled ? 'Note (optional)' : 'Reason shown to the college (optional)'} hint={target.enabled ? 'e.g. Fees paid, documents complete' : 'e.g. Accreditation documents outstanding'}>
                    <Input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />
                </Field>
                <p className="text-xs text-gray-500">You will be asked for your password. The change is written to the audit log.</p>
            </div>
        </FormModal>
    );
}
