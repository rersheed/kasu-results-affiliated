import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { DocumentDuplicateIcon, KeyIcon, PencilSquareIcon, PlusIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import { Card, ConfirmModal, Empty, Field, FormModal, Input, Notice, PageHeader, StatusBadge } from '@/Components/UI';

const blank = { name: '', email: '', phone: '', courses: {} };
const stage = (c) => `Diploma ${c.level}, ${c.semester == 1 ? 'First' : 'Second'} Semester`;

/** Course checkboxes for every programme the school runs, grouped by semester. */
function CoursePicker({ programmes, value, onChange }) {
    const toggle = (pid, code) => {
        const list = value[pid] || [];
        const next = list.includes(code) ? list.filter((c) => c !== code) : [...list, code];
        onChange({ ...value, [pid]: next });
    };
    if (!programmes.length) return <Notice tone="info">Your college has no programmes yet. KASU sets the programmes on the college record.</Notice>;
    return (
        <div className="space-y-4">
            {programmes.map((p) => {
                const groups = p.courses.reduce((acc, c) => ({ ...acc, [stage(c)]: [...(acc[stage(c)] || []), c] }), {});
                return (
                    <div key={p.id} className="rounded-lg border border-gray-200">
                        <div className="border-b bg-gray-50 px-3 py-2 text-sm font-semibold text-gray-800">{p.code} <span className="font-normal text-gray-500">· {p.name}</span> <span className="float-right text-xs font-normal text-gray-500">{(value[p.id] || []).length} chosen</span></div>
                        <div className="grid gap-3 p-3 sm:grid-cols-2">
                            {Object.entries(groups).map(([label, list]) => (
                                <div key={label}>
                                    <div className="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-500">{label}</div>
                                    {list.map((c) => (
                                        <label key={c.code} className="flex items-center gap-2 py-0.5 text-sm">
                                            <input type="checkbox" className="rounded text-brand-600" checked={(value[p.id] || []).includes(c.code)} onChange={() => toggle(p.id, c.code)} />
                                            <span className="font-mono text-xs font-semibold">{c.code}</span> <span className="truncate text-gray-600">{c.title}</span>
                                            {c.type === 'elective' && <span className="text-[10px] text-gray-400">elective</span>}
                                        </label>
                                    ))}
                                </div>
                            ))}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}

export default function Officers({ school, session, sessions, previousSession, canCopy, programmes, officers }) {
    const [editing, setEditing] = useState(null);
    const [reset, setReset] = useState(null);
    const [importing, setImporting] = useState(false);
    const form = useForm(blank);
    const codeOf = Object.fromEntries(programmes.map((p) => [p.id, p.code]));

    const open = (o) => {
        form.clearErrors();
        form.setData(o ? { name: o.name, email: o.email, phone: o.phone || '', courses: { ...o.courses } } : blank);
        setEditing(o || 'new');
    };
    const submit = (e) => {
        e?.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => setEditing(null) };
        form.transform((d) => ({ ...d, session_id: session.id }));
        editing === 'new' ? form.post(route('school.officers.store'), opts) : form.put(route('school.officers.update', editing.id), opts);
    };
    const visit = (name, params = {}) => router.post(route(name, params), { session_id: session.id }, { preserveScroll: true });

    return (
        <AppLayout title="Result officers">
            <Head title="Result officers" />
            <PageHeader title="Result officers" subtitle={`Staff of ${school.name} who enter scores. Each officer enters scores only for the courses you assign, and cannot submit results, register students or change course registration.`}
                actions={<>
                    <ImportButtons type="school-officers" title="result officers" params={{ session_id: session.id }} filled onUpload={() => setImporting(true)} />
                    <button className="btn-primary" onClick={() => open(null)}><PlusIcon className="h-4 w-4" /> Add officer</button>
                </>} />

            <Card bodyClass="p-0" title={`${officers.length} officer${officers.length === 1 ? '' : 's'}`} actions={
                <div className="flex flex-wrap items-center gap-2">
                    <label className="text-xs font-semibold text-gray-500">Courses for</label>
                    <select className="input w-40" value={session.id} onChange={(e) => router.get(route('school.officers.index'), { session_id: e.target.value }, { preserveState: true })}>
                        {sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </select>
                    {previousSession && <button className="btn-secondary btn-sm" disabled={!canCopy} title={canCopy ? '' : `No officer had courses in ${previousSession.name}`} onClick={() => visit('school.officers.copy')}><DocumentDuplicateIcon className="h-4 w-4" /> Copy {previousSession.name} assignments</button>}
                </div>}>
                {!officers.length ? <Empty title="No result officers yet">Add an officer and choose the courses they may enter scores for. They can sign in at once; their temporary password must be changed at first login.</Empty> : (
                    <div className="overflow-x-auto">
                        <table className="table-std">
                            <thead><tr><th>Officer</th><th>Phone</th><th>Courses in {session.name}</th><th>Status</th><th></th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {officers.map((o) => {
                                    const chips = Object.entries(o.courses || {}).flatMap(([pid, codes]) => codes.map((c) => `${codeOf[pid] || ''} ${c}`));
                                    return (
                                        <tr key={o.id}>
                                            <td><div className="font-semibold text-gray-900">{o.name}</div><div className="text-xs text-gray-500">{o.email}</div></td>
                                            <td className="text-xs">{o.phone || '—'}</td>
                                            <td>{chips.length ? <div className="flex max-w-xl flex-wrap gap-1">{chips.map((c) => <span key={c} className="rounded bg-brand-50 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-brand-700">{c}</span>)}</div> : <span className="text-xs text-amber-700">No courses for this session</span>}</td>
                                            <td><StatusBadge status={o.is_active ? 'active' : 'suspended'} />{o.must_change_password && <div className="mt-1 text-[10px] text-gray-500">Has not signed in yet</div>}</td>
                                            <td className="whitespace-nowrap text-right">
                                                <button className="btn-secondary btn-sm" onClick={() => open(o)}><PencilSquareIcon className="h-4 w-4" /> Edit</button>{' '}
                                                <button className="btn-secondary btn-sm" onClick={() => setReset(o)}><KeyIcon className="h-4 w-4" /> Reset password</button>{' '}
                                                <button className="btn-secondary btn-sm" onClick={() => visit('school.officers.toggle', o.id)}>{o.is_active ? 'Deactivate' : 'Activate'}</button>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>

            <FormModal show={!!editing} onClose={() => setEditing(null)} title={editing === 'new' ? 'Add result officer' : `Edit ${editing?.name || ''}`} maxWidth="3xl"
                footer={<><button className="btn-secondary" onClick={() => setEditing(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={submit}>{editing === 'new' ? 'Add and send login' : 'Save'}</button></>}>
                <form onSubmit={submit} className="space-y-4">
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Field label="Name" error={form.errors.name}><Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} /></Field>
                        <Field label="Email" error={form.errors.email} hint={editing === 'new' ? 'The login is sent here' : null}><Input type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} /></Field>
                        <Field label="Phone" error={form.errors.phone}><Input value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} /></Field>
                    </div>
                    <Field label={`Courses this officer may enter scores for in ${session.name}`} error={form.errors.courses}>
                        <CoursePicker programmes={programmes} value={form.data.courses} onChange={(v) => form.setData('courses', v)} />
                    </Field>
                </form>
            </FormModal>

            <ConfirmModal show={!!reset} onClose={() => setReset(null)} title="Reset officer password?" confirmLabel="Reset and send"
                onConfirm={() => router.post(route('school.officers.reset', reset.id), {}, { preserveScroll: true, onFinish: () => setReset(null) })}>
                A new temporary password will be created for {reset?.name} and sent to {reset?.email}. They will be signed out everywhere and must choose a new password at their next sign-in.
            </ConfirmModal>
            <ImportModal show={importing} onClose={() => setImporting(false)} type="school-officers" title="Result officers" params={{ session_id: session.id }} filled reload={['officers', 'canCopy']} />
        </AppLayout>
    );
}
