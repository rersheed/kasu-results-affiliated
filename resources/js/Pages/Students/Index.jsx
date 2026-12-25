import { Head, Link, router, useForm } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import { ArrowDownTrayIcon, ArrowUpTrayIcon, MagnifyingGlassIcon, PlusIcon, UserPlusIcon, ArrowRightCircleIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal from '@/Components/ImportExcel';
import { Card, Empty, Field, FormModal, Input, Notice, PageHeader, Pagination, ProgressBar, StatusBadge, toast } from '@/Components/UI';

const blank = { surname: '', other_names: '', sex: '', dob: '', phone: '', email: '', state: 'Kaduna', lga: '', programme_id: '', entry_session_id: '' };

function StudentForm({ form, programmes, sessions, isNew }) {
    const set = (k) => (e) => form.setData(k, e.target.value);
    const e = form.errors;
    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Surname" error={e.surname}><Input value={form.data.surname} onChange={set('surname')} /></Field>
            <Field label="Other names" error={e.other_names}><Input value={form.data.other_names} onChange={set('other_names')} /></Field>
            <Field label="Sex" error={e.sex}><select className="input" value={form.data.sex || ''} onChange={set('sex')}><option value="">—</option><option value="F">Female</option><option value="M">Male</option></select></Field>
            <Field label="Date of birth" error={e.dob} hint="Used to catch duplicate registrations"><Input type="date" value={form.data.dob || ''} onChange={set('dob')} /></Field>
            <Field label="Phone" error={e.phone}><Input value={form.data.phone || ''} onChange={set('phone')} /></Field>
            <Field label="Email" error={e.email}><Input value={form.data.email || ''} onChange={set('email')} /></Field>
            <Field label="State" error={e.state}><Input value={form.data.state || ''} onChange={set('state')} /></Field>
            <Field label="LGA" error={e.lga}><Input value={form.data.lga || ''} onChange={set('lga')} /></Field>
            {isNew && <>
                <Field label="Programme" error={e.programme_id} hint="The matric number is given automatically when you save"><select className="input" value={form.data.programme_id} onChange={set('programme_id')}><option value="">Choose…</option>{programmes.map((p) => <option key={p.id} value={p.id}>{p.code} — {p.name}</option>)}</select></Field>
                <Field label="Entry session" error={e.entry_session_id} hint="An earlier session registers the student for the backlog too"><select className="input" value={form.data.entry_session_id} onChange={set('entry_session_id')}><option value="">Choose…</option>{sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></Field>
            </>}
        </div>
    );
}

function UploadModal({ show, onClose, school, programmes }) {
    const [programme, setProgramme] = useState('');
    const [file, setFile] = useState(null);
    const [progress, setProgress] = useState(0);
    const [busy, setBusy] = useState(false);
    const [preview, setPreview] = useState(null);
    const [done, setDone] = useState(null);
    const reset = () => { setFile(null); setPreview(null); setDone(null); setProgress(0); };
    async function upload() {
        const fd = new FormData();
        fd.append('file', file); fd.append('programme_id', programme); if (school) fd.append('school_id', school.id);
        setBusy(true);
        try {
            const { data } = await axios.post(route('students.upload'), fd, { onUploadProgress: (e) => setProgress(Math.round((e.loaded * 100) / (e.total || 1))) });
            setPreview(data);
        } catch (e) { toast(e.response?.data?.message || 'Upload failed', 'error'); }
        setBusy(false);
    }
    async function commit() {
        setBusy(true);
        try {
            const { data } = await axios.post(route('students.upload.commit', preview.batch_id));
            setDone(data); toast(data.message); router.reload({ only: ['students'] });
        } catch (e) { toast(e.response?.data?.message || 'Could not save', 'error'); }
        setBusy(false);
    }
    return (
        <FormModal show={show} onClose={() => { onClose(); reset(); }} title="Register students from Excel" maxWidth="4xl"
            footer={<><button className="btn-secondary" onClick={() => { onClose(); reset(); }}>Close</button>
                {preview && !done && <button className="btn-primary" disabled={busy || !preview.rows.length} onClick={commit}>Register {preview.rows.length} students</button>}</>}>
            {done ? (
                <div className="space-y-3">
                    <Notice tone="success">{done.message} Each student got a matric number and their core courses.</Notice>
                    <div className="max-h-80 overflow-y-auto rounded border"><table className="table-std"><thead><tr><th>Matric no</th><th>Name</th></tr></thead><tbody>{done.created.map((c) => <tr key={c.reg_no}><td className="font-mono text-xs">{c.reg_no}</td><td>{c.name}</td></tr>)}</tbody></table></div>
                </div>
            ) : !preview ? (
                <div className="space-y-4">
                    <ol className="list-decimal space-y-1 pl-5 text-sm text-gray-600"><li>Choose the programme and download its template.</li><li>Fill one student per row and save the file.</li><li>Upload it. You will see every row checked before anything is saved.</li></ol>
                    <div className="flex flex-wrap items-end gap-3">
                        <Field label="Programme" className="min-w-[280px] flex-1"><select className="input" value={programme} onChange={(e) => setProgramme(e.target.value)}><option value="">Choose…</option>{programmes.map((p) => <option key={p.id} value={p.id}>{p.code} — {p.name}</option>)}</select></Field>
                        <a className={`btn-secondary ${!programme ? 'pointer-events-none opacity-50' : ''}`} href={programme ? route('students.template', { programme_id: programme, school_id: school?.id }) : '#'}><ArrowDownTrayIcon className="h-4 w-4" /> Download template</a>
                    </div>
                    <input type="file" accept=".xlsx,.xls,.csv" className="block text-sm" onChange={(e) => setFile(e.target.files[0])} />
                    {busy && <ProgressBar value={progress} />}
                    <button className="btn-primary" disabled={!file || !programme || busy} onClick={upload}><ArrowUpTrayIcon className="h-4 w-4" /> Upload and check</button>
                </div>
            ) : (
                <div className="space-y-3">
                    <Notice tone={preview.errors.length ? 'warning' : 'success'}>{preview.rows.length} rows are ready. {preview.errors.length} rows have problems and will be skipped — fix them in the file and upload again.</Notice>
                    {preview.errors.length > 0 && <ul className="max-h-40 overflow-y-auto rounded border border-red-200 bg-red-50 p-3 text-xs text-red-800">{preview.errors.map((e, i) => <li key={i}>Row {e.line}{e.name ? ` (${e.name})` : ''}: {e.message}</li>)}</ul>}
                    <div className="max-h-80 overflow-y-auto rounded border">
                        <table className="table-std"><thead><tr><th>Row</th><th>Surname</th><th>Other names</th><th>Sex</th><th>Date of birth</th><th>Entry session</th></tr></thead>
                            <tbody>{preview.rows.map((r) => <tr key={r.line}><td>{r.line}</td><td>{r.surname}</td><td>{r.other_names}</td><td>{r.sex}</td><td>{r.dob}</td><td>{r.session}</td></tr>)}</tbody></table>
                    </div>
                </div>
            )}
        </FormModal>
    );
}

function PromoteModal({ show, onClose, candidates, school, session }) {
    const all = [...(candidates?.promote || []).map((s) => ({ ...s, kind: 'promote' })), ...(candidates?.spillover || []).map((s) => ({ ...s, kind: 'spillover' }))];
    const [sel, setSel] = useState([]);
    const toggle = (id) => setSel((x) => (x.includes(id) ? x.filter((y) => y !== id) : [...x, id]));
    return (
        <FormModal show={show} onClose={onClose} title={`Register returning students for ${session?.name}`} maxWidth="3xl"
            footer={<><button className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={!sel.length} onClick={() => router.post(route('students.promote'), { school_id: school?.id, session_id: session.id, student_ids: sel }, { onSuccess: () => { setSel([]); onClose(); } })}>Register {sel.length} students</button></>}>
            {!all.length ? <Empty title="No returning students to register">Last session's Diploma 1 students and students with carry-overs appear here.</Empty> : (
                <>
                    <p className="mb-3 text-sm text-gray-600">Diploma 1 students move to Diploma 2. Spillover students return to clear their carry-overs. Core courses and carry-overs are added automatically.</p>
                    <label className="mb-2 flex items-center gap-2 text-sm font-semibold"><input type="checkbox" className="rounded text-brand-600" checked={sel.length === all.length} onChange={(e) => setSel(e.target.checked ? all.map((s) => s.id) : [])} /> Select all ({all.length})</label>
                    <div className="max-h-96 overflow-y-auto rounded border">
                        <table className="table-std"><tbody className="divide-y">{all.map((s) => (
                            <tr key={s.id}><td className="w-8"><input type="checkbox" className="rounded text-brand-600" checked={sel.includes(s.id)} onChange={() => toggle(s.id)} /></td>
                                <td className="font-mono text-xs">{s.number}</td><td>{s.full_name}</td><td>{s.programme?.code}</td>
                                <td><span className={`rounded px-2 py-0.5 text-xs font-semibold ${s.kind === 'promote' ? 'bg-blue-50 text-blue-700' : 'bg-orange-100 text-orange-800'}`}>{s.kind === 'promote' ? 'Diploma 1 → Diploma 2' : 'Spillover (carry-overs)'}</span></td></tr>
                        ))}</tbody></table>
                    </div>
                </>
            )}
        </FormModal>
    );
}

export default function Students({ students, filters, schools, programmes, sessions, school, candidates, canManage }) {
    const [mode, setMode] = useState(null);
    const [editing, setEditing] = useState(null);
    const [statusFor, setStatusFor] = useState(null);
    const form = useForm(blank);
    const statusForm = useForm({ status: 'withdrawn', reason: '' });
    const session = sessions.find((s) => s.id === Number(filters.session_id));
    const apply = (patch) => router.get(route('students.index'), { ...filters, ...patch }, { preserveState: true, preserveScroll: true });
    const openNew = () => { form.clearErrors(); form.setData({ ...blank, school_id: school?.id, entry_session_id: filters.session_id || '' }); setMode('new'); };
    const openEdit = (s) => { form.clearErrors(); form.setData({ ...blank, ...s, dob: s.dob?.slice(0, 10) || '' }); setEditing(s); };
    const promoteCount = (candidates?.promote?.length || 0) + (candidates?.spillover?.length || 0);
    return (
        <AppLayout title="Students">
            <Head title="Students" />
            <PageHeader title="Students" subtitle={school ? `${school.name} · ${session?.name || ''}` : 'Choose a college to register students.'}
                actions={canManage && school && <>
                    {promoteCount > 0 && <button className="btn-gold" onClick={() => setMode('promote')}><ArrowRightCircleIcon className="h-4 w-4" /> Register returning ({promoteCount})</button>}
                    <button className="btn-secondary" onClick={() => setMode('upload')} title="Register new students from Excel"><ArrowUpTrayIcon className="h-4 w-4" /> Upload Excel</button>
                    <button className="btn-secondary" onClick={() => setMode('details')} title="Edit existing students' details in Excel"><ArrowUpTrayIcon className="h-4 w-4" /> Update details</button>
                    <button className="btn-primary" onClick={openNew}><UserPlusIcon className="h-4 w-4" /> Add student</button>
                </>} />
            <div className="card mb-4 flex flex-wrap items-end gap-3 p-3">
                {schools.length > 0 && <div className="min-w-[220px] flex-1"><label className="label">College</label><select className="input" value={filters.school_id || ''} onChange={(e) => apply({ school_id: e.target.value, programme_id: '' })}><option value="">All colleges</option>{schools.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></div>}
                <div className="min-w-[200px] flex-1"><label className="label">Programme</label><select className="input" value={filters.programme_id || ''} onChange={(e) => apply({ programme_id: e.target.value })}><option value="">All</option>{programmes.map((p) => <option key={p.id} value={p.id}>{p.code} — {p.name}</option>)}</select></div>
                <div className="w-36"><label className="label">Session</label><select className="input" value={filters.session_id || ''} onChange={(e) => apply({ session_id: e.target.value })}>{sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></div>
                <div className="w-36"><label className="label">Level</label><select className="input" value={filters.level || ''} onChange={(e) => apply({ level: e.target.value })}><option value="">All</option><option value="1">Diploma 1</option><option value="2">Diploma 2</option></select></div>
                <div className="w-36"><label className="label">Status</label><select className="input" value={filters.status || ''} onChange={(e) => apply({ status: e.target.value })}><option value="">Any</option>{['active', 'spillover', 'graduated', 'withdrawn', 'deferred'].map((s) => <option key={s} value={s}>{s}</option>)}</select></div>
                <form className="relative min-w-[200px] flex-1" onSubmit={(e) => { e.preventDefault(); apply({ search: e.target.q.value }); }}><label className="label">Search</label><MagnifyingGlassIcon className="absolute bottom-2.5 left-2.5 h-4 w-4 text-gray-400" /><input name="q" defaultValue={filters.search} className="input pl-8" placeholder="Matric no or name" /></form>
            </div>
            <Card bodyClass="p-0" title={`${students.total} students`}>
                {!students.data.length ? <Empty title="No students found">{canManage && school ? 'Add students one by one or upload an Excel list.' : 'Change the filters above.'}</Empty> : (
                    <div className="overflow-x-auto">
                        <table className="table-std">
                            <thead><tr><th>Matric no</th><th>Name</th><th>Sex</th>{!school && <th>College</th>}<th>Programme</th><th>Entry</th><th>Level now</th><th>Status</th><th></th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {students.data.map((s) => (
                                    <tr key={s.id}>
                                        <td className="font-mono text-xs">{s.number}</td>
                                        <td className="font-semibold">{s.full_name}{s.carry_overs > 0 && <span className="ml-2 rounded bg-orange-100 px-1.5 py-0.5 text-[10px] font-bold text-orange-700">{s.carry_overs} C/O</span>}</td>
                                        <td>{s.sex}</td>{!school && <td className="text-xs">{s.school?.code}</td>}<td>{s.programme?.code}</td><td className="text-xs">{s.entry_session?.name}</td>
                                        <td className="text-xs">{s.session_level ? `Diploma ${s.session_level}` : '—'}</td>
                                        <td><StatusBadge status={s.status} /></td>
                                        <td className="whitespace-nowrap text-right">
                                            <Link className="btn-secondary btn-sm" href={route('students.show', s.id)}>View</Link>{' '}
                                            {canManage && <><button className="btn-secondary btn-sm" onClick={() => openEdit(s)}>Edit</button>{' '}<button className="btn-secondary btn-sm" onClick={() => { statusForm.reset(); setStatusFor(s); }}>Status</button></>}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination links={students.links} />
            </Card>
            <FormModal show={mode === 'new'} onClose={() => setMode(null)} title="Add student" maxWidth="2xl"
                footer={<><button className="btn-secondary" onClick={() => setMode(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={() => form.post(route('students.store'), { preserveScroll: true, onSuccess: () => setMode(null) })}>Register</button></>}>
                <StudentForm form={form} programmes={programmes} sessions={sessions} isNew />
            </FormModal>
            <FormModal show={!!editing} onClose={() => setEditing(null)} title={`Edit ${editing?.number || ''}`} maxWidth="2xl"
                footer={<><button className="btn-secondary" onClick={() => setEditing(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={() => form.put(route('students.update', editing.id), { preserveScroll: true, onSuccess: () => setEditing(null) })}>Save</button></>}>
                <StudentForm form={form} programmes={programmes} sessions={sessions} />
            </FormModal>
            <FormModal show={!!statusFor} onClose={() => setStatusFor(null)} title={`Change status · ${statusFor?.full_name || ''}`} maxWidth="md"
                footer={<><button className="btn-secondary" onClick={() => setStatusFor(null)}>Cancel</button><button className="btn-primary" disabled={statusForm.processing} onClick={() => statusForm.post(route('students.status', statusFor.id), { preserveScroll: true, onSuccess: () => setStatusFor(null) })}>Save</button></>}>
                <div className="space-y-4">
                    <Field label="New status"><select className="input" value={statusForm.data.status} onChange={(e) => statusForm.setData('status', e.target.value)}><option value="withdrawn">Withdrawn</option><option value="deferred">Deferred</option><option value="active">Active</option></select></Field>
                    <Field label="Reason" error={statusForm.errors.reason}><textarea className="input" rows={3} value={statusForm.data.reason} onChange={(e) => statusForm.setData('reason', e.target.value)} /></Field>
                    <p className="text-xs text-gray-500">Withdrawn and deferred students drop off score sheets but keep all their results.</p>
                </div>
            </FormModal>
            {school && <ImportModal show={mode === 'details'} onClose={() => setMode(null)} type="students" title="Student details" params={{ school_id: school.id, programme_id: filters.programme_id || '' }} reload={['students']}
                steps={['Download the student list: it is filled with the current details' + (filters.programme_id ? ' of the chosen programme' : '') + '.', 'Edit names, sex, date of birth, phone, email, state or LGA in Excel. Matric number, programme and entry session cannot be changed here.', 'Upload it. Rows are matched by matric number and only changed cells are saved; the duplicate check (name + date of birth) still applies.']} />}
            <UploadModal show={mode === 'upload'} onClose={() => setMode(null)} school={school} programmes={programmes} />
            <PromoteModal show={mode === 'promote'} onClose={() => setMode(null)} candidates={candidates} school={school} session={session} />
        </AppLayout>
    );
}
