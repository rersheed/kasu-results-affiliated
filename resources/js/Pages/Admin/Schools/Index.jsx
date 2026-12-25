import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PlusIcon, KeyIcon, PencilSquareIcon, MagnifyingGlassIcon, LockClosedIcon, LockOpenIcon, DocumentTextIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import { EntryBadge, EntryModal } from '@/Components/ResultEntry';
import { Card, ConfirmModal, Empty, Field, FormModal, Input, PageHeader, StatusBadge } from '@/Components/UI';

const blankSchool = { name: '', short_name: '', code: '', address: '', lga: '', state: 'Kaduna', email: '', phone: '', programme_ids: [], allow_extra_users: true, admin_name: '', admin_email: '', status: 'active' };

export default function Schools({ schools, programmes, filters, entrySession, sessions }) {
    const [importing, setImporting] = useState(false);
    const [selected, setSelected] = useState([]);
    const [entryTarget, setEntryTarget] = useState(null);
    const [letterTarget, setLetterTarget] = useState(null);
    const pickLetters = (enabled, list) => setLetterTarget({ enabled, schools: list.map((s) => ({ id: s.id, code: s.code })) });
    const saveLetters = () => router.post(route('admin.letters.switch'), { school_ids: letterTarget.schools.map((s) => s.id), enabled: letterTarget.enabled }, { preserveScroll: true, onSuccess: () => setSelected([]), onFinish: () => setLetterTarget(null) });
    const toggleSel = (id) => setSelected((x) => (x.includes(id) ? x.filter((y) => y !== id) : [...x, id]));
    const allSel = schools.length > 0 && selected.length === schools.length;
    const pick = (enabled, list) => setEntryTarget({ enabled, schools: list.map((s) => ({ id: s.id, code: s.code })) });
    const reload = (params) => router.get(route('admin.schools.index'), { ...filters, ...params }, { preserveState: true });
    const [editing, setEditing] = useState(null);
    const [reset, setReset] = useState(null);
    const form = useForm(blankSchool);
    const open = (s) => {
        form.clearErrors();
        form.setData(s ? { ...blankSchool, ...s, programme_ids: s.programmes.map((p) => p.id) } : blankSchool);
        setEditing(s || 'new');
    };
    const submit = (e) => {
        e.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => setEditing(null) };
        editing === 'new' ? form.post(route('admin.schools.store'), opts) : form.put(route('admin.schools.update', editing.id), opts);
    };
    const toggleProg = (id) => form.setData('programme_ids', form.data.programme_ids.includes(id) ? form.data.programme_ids.filter((x) => x !== id) : [...form.data.programme_ids, id]);
    const e = form.errors;
    return (
        <AppLayout title="Affiliated colleges">
            <Head title="Affiliated colleges" />
            <PageHeader title="Affiliated colleges" subtitle="Register a college and its first login. The college completes its own profile." actions={<><ImportButtons type="schools" title="colleges" onUpload={() => setImporting(true)} /><button className="btn-primary" onClick={() => open(null)}><PlusIcon className="h-4 w-4" /> Register college</button></>} />
            <Card bodyClass="p-0" title={`${schools.length} colleges`} actions={
                <div className="flex flex-wrap items-center gap-2">
                    {entrySession && <>
                        <select className="input w-36" value={filters.session_id || ''} onChange={(e) => reload({ session_id: e.target.value })} title="Session for the result entry column">
                            {sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                        <select className="input w-40" value={filters.entry || ''} onChange={(e) => reload({ entry: e.target.value || undefined })}>
                            <option value="">All colleges</option><option value="blocked">Blocked from entry</option><option value="enabled">Entry enabled</option>
                        </select>
                    </>}
                    <form onSubmit={(ev) => { ev.preventDefault(); reload({ search: ev.target.search.value }); }} className="relative">
                        <MagnifyingGlassIcon className="absolute left-2.5 top-2.5 h-4 w-4 text-gray-400" />
                        <input name="search" defaultValue={filters.search} placeholder="Search name or code" className="input w-60 pl-8" />
                    </form>
                </div>}>
                {selected.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2 border-b bg-brand-50 px-5 py-2 text-sm">
                        <span className="font-semibold text-brand-800">{selected.length} selected</span>
                        {entrySession && <>
                            <button className="btn-primary btn-sm" onClick={() => pick(true, schools.filter((s) => selected.includes(s.id)))}><LockOpenIcon className="h-4 w-4" /> Enable result entry</button>
                            <button className="btn-secondary btn-sm" onClick={() => pick(false, schools.filter((s) => selected.includes(s.id)))}><LockClosedIcon className="h-4 w-4" /> Block result entry</button>
                        </>}
                        <button className="btn-secondary btn-sm" onClick={() => pickLetters(true, schools.filter((s) => selected.includes(s.id)))}><DocumentTextIcon className="h-4 w-4" /> Enable letters</button>
                        <button className="btn-secondary btn-sm" onClick={() => pickLetters(false, schools.filter((s) => selected.includes(s.id)))}>Disable letters</button>
                        <button className="text-xs font-semibold text-gray-500 hover:underline" onClick={() => setSelected([])}>Clear</button>
                    </div>
                )}
                {!schools.length ? <Empty title="No colleges yet">Register the first affiliated college.</Empty> : (
                    <div className="overflow-x-auto">
                        <table className="table-std">
                            <thead><tr><th className="w-8"><input type="checkbox" className="rounded text-brand-600" aria-label="Select all" checked={allSel} onChange={() => setSelected(allSel ? [] : schools.map((s) => s.id))} /></th><th>College</th><th>Code</th><th>Programmes</th><th className="text-center">Students</th><th className="text-center">Users</th><th>Status</th>{entrySession && <th>Result entry {entrySession.name}</th>}<th>Letters</th><th></th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {schools.map((s) => (
                                    <tr key={s.id}>
                                        <td><input type="checkbox" className="rounded text-brand-600" aria-label={`Select ${s.code}`} checked={selected.includes(s.id)} onChange={() => toggleSel(s.id)} /></td>
                                        <td><div className="font-semibold text-gray-900">{s.name}</div><div className="text-xs text-gray-500">{[s.address, s.lga, s.state].filter(Boolean).join(', ')}</div></td>
                                        <td className="font-mono text-xs">{s.code}</td>
                                        <td><div className="flex flex-wrap gap-1">{s.programmes.map((p) => <span key={p.id} className="rounded bg-brand-50 px-1.5 py-0.5 text-xs font-semibold text-brand-700">{p.code}</span>)}</div></td>
                                        <td className="text-center">{s.students_count}</td>
                                        <td className="text-center">{s.users_count}</td>
                                        <td><StatusBadge status={s.status} /></td>
                                        {entrySession && (
                                            <td className="whitespace-nowrap">
                                                <div className="flex items-center gap-2">
                                                    <EntryBadge entry={s.result_entry} />
                                                    {s.result_entry.enabled
                                                        ? <button className="text-xs font-semibold text-gray-600 hover:underline" onClick={() => pick(false, [s])}>Block</button>
                                                        : <button className="text-xs font-semibold text-brand-700 hover:underline" onClick={() => pick(true, [s])}>Enable</button>}
                                                </div>
                                                {!s.result_entry.enabled && s.result_entry.note && <div className="mt-0.5 max-w-[14rem] truncate text-[11px] text-gray-500" title={s.result_entry.note}>{s.result_entry.note}</div>}
                                            </td>
                                        )}
                                        <td className="whitespace-nowrap">
                                            <div className="flex items-center gap-2">
                                                <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold ${s.letters_enabled ? 'bg-green-100 text-green-700' : 'bg-gray-200 text-gray-700'}`}>{s.letters_enabled ? 'Enabled' : 'Disabled'}</span>
                                                {s.letters_enabled
                                                    ? <button className="text-xs font-semibold text-gray-600 hover:underline" onClick={() => pickLetters(false, [s])}>Disable</button>
                                                    : <button className="text-xs font-semibold text-brand-700 hover:underline" onClick={() => pickLetters(true, [s])}>Enable</button>}
                                            </div>
                                        </td>
                                        <td className="whitespace-nowrap text-right">
                                            <button className="btn-secondary btn-sm" onClick={() => open(s)}><PencilSquareIcon className="h-4 w-4" /> Edit</button>{' '}
                                            <button className="btn-secondary btn-sm" onClick={() => setReset(s)}><KeyIcon className="h-4 w-4" /> Reset login</button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Card>

            <FormModal show={!!editing} onClose={() => setEditing(null)} title={editing === 'new' ? 'Register college' : `Edit ${editing?.name || ''}`} maxWidth="3xl"
                footer={<><button className="btn-secondary" onClick={() => setEditing(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={submit}>{editing === 'new' ? 'Register and send login' : 'Save'}</button></>}>
                <form onSubmit={submit} className="grid gap-4 sm:grid-cols-6">
                    <Field label="College name" error={e.name} className="sm:col-span-4"><Input value={form.data.name} onChange={(ev) => form.setData('name', ev.target.value)} /></Field>
                    <Field label="Code" error={e.code} className="sm:col-span-2" hint="Used in matric numbers"><Input value={form.data.code} onChange={(ev) => form.setData('code', ev.target.value.toUpperCase())} /></Field>
                    <Field label="Short name" error={e.short_name} className="sm:col-span-2"><Input value={form.data.short_name || ''} onChange={(ev) => form.setData('short_name', ev.target.value)} /></Field>
                    <Field label="Email" error={e.email} className="sm:col-span-2"><Input type="email" value={form.data.email || ''} onChange={(ev) => form.setData('email', ev.target.value)} /></Field>
                    <Field label="Phone" error={e.phone} className="sm:col-span-2"><Input value={form.data.phone || ''} onChange={(ev) => form.setData('phone', ev.target.value)} /></Field>
                    <Field label="Address" error={e.address} className="sm:col-span-6"><Input value={form.data.address || ''} onChange={(ev) => form.setData('address', ev.target.value)} /></Field>
                    <Field label="LGA" error={e.lga} className="sm:col-span-3"><Input value={form.data.lga || ''} onChange={(ev) => form.setData('lga', ev.target.value)} /></Field>
                    <Field label="State" error={e.state} className="sm:col-span-3"><Input value={form.data.state || ''} onChange={(ev) => form.setData('state', ev.target.value)} /></Field>
                    <Field label="Programmes this college runs" error={e.programme_ids} className="sm:col-span-6">
                        <div className="grid gap-2 sm:grid-cols-2">
                            {programmes.map((p) => (
                                <label key={p.id} className="flex items-center gap-2 rounded-lg border px-3 py-2 text-sm">
                                    <input type="checkbox" className="rounded text-brand-600" checked={form.data.programme_ids.includes(p.id)} onChange={() => toggleProg(p.id)} />
                                    <span><b>{p.code}</b> — {p.name}</span>
                                </label>
                            ))}
                        </div>
                    </Field>
                    <label className="flex items-center gap-2 text-sm sm:col-span-6"><input type="checkbox" className="rounded text-brand-600" checked={!!form.data.allow_extra_users} onChange={(ev) => form.setData('allow_extra_users', ev.target.checked)} /> College may add more users (e.g. a result officer)</label>
                    {editing === 'new' ? (
                        <div className="rounded-lg bg-brand-50 p-4 sm:col-span-6">
                            <div className="mb-3 text-sm font-semibold text-brand-800">First college admin login</div>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label="Admin name" error={e.admin_name}><Input value={form.data.admin_name} onChange={(ev) => form.setData('admin_name', ev.target.value)} /></Field>
                                <Field label="Admin email" error={e.admin_email} hint="The login is sent here"><Input type="email" value={form.data.admin_email} onChange={(ev) => form.setData('admin_email', ev.target.value)} /></Field>
                            </div>
                        </div>
                    ) : (
                        <Field label="Status" className="sm:col-span-2"><select className="input" value={form.data.status} onChange={(ev) => form.setData('status', ev.target.value)}><option value="active">Active</option><option value="suspended">Suspended</option></select></Field>
                    )}
                </form>
            </FormModal>
            <ConfirmModal show={!!reset} onClose={() => setReset(null)} title="Reset college login?" confirmLabel="Reset and send"
                onConfirm={() => router.post(route('admin.schools.reset', reset.id), {}, { onFinish: () => setReset(null) })}>
                A new temporary password will be created for {reset?.name}'s first admin account and sent by email.
            </ConfirmModal>
            <ConfirmModal show={!!letterTarget} onClose={() => setLetterTarget(null)} title={letterTarget?.enabled ? 'Enable letters?' : 'Disable letters?'} confirmLabel={letterTarget?.enabled ? 'Enable letters' : 'Disable letters'} onConfirm={saveLetters}>
                {letterTarget?.enabled
                    ? <>The college admin of {letterTarget?.schools.map((s) => s.code).join(', ')} will be able to generate admission letters, and To Whom It May Concern letters for students whose four semesters are approved.</>
                    : <>{letterTarget?.schools.map((s) => s.code).join(', ')} will no longer be able to generate letters. Letters already issued stay valid.</>}
            </ConfirmModal>
            <EntryModal target={entryTarget} session={entrySession} onClose={(done) => { setEntryTarget(null); if (done) setSelected([]); }} />
            <ImportModal show={importing} onClose={() => setImporting(false)} type="schools" title="Affiliated colleges" filled reload={['schools']} />
        </AppLayout>
    );
}
