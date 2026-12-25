import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowDownTrayIcon, DocumentTextIcon, NoSymbolIcon, CheckBadgeIcon, MagnifyingGlassIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ConfirmModal, Empty, Field, FormModal, Input, PageHeader, Pagination, StatusBadge } from '@/Components/UI';

/** A letter button: opens the PDF in a new tab, or shows why it is not available yet. */
export function LetterButton({ studentId, type, refusal, label }) {
    if (refusal) {
        return <span className="inline-flex cursor-not-allowed items-center gap-1 rounded-lg border border-dashed border-gray-300 px-2.5 py-1 text-xs font-semibold text-gray-400" title={refusal}><DocumentTextIcon className="h-4 w-4" /> {label}</span>;
    }
    return <a href={route('letters.show', [studentId, type])} target="_blank" rel="noopener" className="btn-secondary btn-sm"><DocumentTextIcon className="h-4 w-4" /> {label}</a>;
}

export default function Letters({ students, filters, isKasu, schools, programmes, sessions, types }) {
    const reload = (params) => router.get(route('letters.index'), { ...filters, ...params, page: undefined }, { preserveState: true, preserveScroll: true });
    const [bulk, setBulk] = useState({ type: 'admission', programme_id: filters.programme_id || '', session_id: filters.session_id || '', school_id: filters.school_id || '' });
    const [revoking, setRevoking] = useState(null);
    const [cert, setCert] = useState(null);
    const revokeForm = useForm({ reason: '' });
    const bulkUrl = bulk.programme_id && bulk.session_id ? route('letters.bulk', Object.fromEntries(Object.entries(bulk).filter(([, v]) => v))) : null;
    const rows = students.data;

    return (
        <AppLayout title="Letters">
            <Head title="Letters" />
            <PageHeader title="Letters" subtitle="Admission letters, and To Whom It May Concern letters once all four semesters are approved. PDF only; each has a reference number and a QR code for verification."
                actions={isKasu && <Link href={route('admin.letters.wording')} className="btn-secondary">Letter wording</Link>} />

            <Card title="Letters for a whole class" className="mb-4">
                <div className="flex flex-wrap items-end gap-3">
                    <Field label="Letter"><select className="input w-56" value={bulk.type} onChange={(e) => setBulk({ ...bulk, type: e.target.value })}>{Object.entries(types).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></Field>
                    {isKasu && <Field label="College"><select className="input w-56" value={bulk.school_id} onChange={(e) => setBulk({ ...bulk, school_id: e.target.value })}><option value="">All colleges</option>{schools.map((s) => <option key={s.id} value={s.id}>{s.code} — {s.name}</option>)}</select></Field>}
                    <Field label="Programme"><select className="input w-44" value={bulk.programme_id} onChange={(e) => setBulk({ ...bulk, programme_id: e.target.value })}><option value="">Choose…</option>{programmes.map((p) => <option key={p.id} value={p.id}>{p.code}</option>)}</select></Field>
                    <Field label="Entry session"><select className="input w-40" value={bulk.session_id} onChange={(e) => setBulk({ ...bulk, session_id: e.target.value })}><option value="">Choose…</option>{sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></Field>
                    {bulkUrl
                        ? <a href={bulkUrl} target="_blank" rel="noopener" className="btn-primary"><ArrowDownTrayIcon className="h-4 w-4" /> One PDF, a letter per page</a>
                        : <button className="btn-primary" disabled><ArrowDownTrayIcon className="h-4 w-4" /> One PDF, a letter per page</button>}
                </div>
                <p className="mt-2 text-xs text-gray-500">Only students who can get the letter are included. A student keeps the same reference number every time the letter is downloaded.</p>
            </Card>

            <Card bodyClass="p-0" title={`${students.total} students`} actions={
                <div className="flex flex-wrap items-center gap-2">
                    {isKasu && <select className="input w-44" value={filters.school_id || ''} onChange={(e) => reload({ school_id: e.target.value || undefined })}><option value="">All colleges</option>{schools.map((s) => <option key={s.id} value={s.id}>{s.code}{s.letters_enabled ? '' : ' (letters off)'}</option>)}</select>}
                    <select className="input w-32" value={filters.programme_id || ''} onChange={(e) => reload({ programme_id: e.target.value || undefined })}><option value="">Programme</option>{programmes.map((p) => <option key={p.id} value={p.id}>{p.code}</option>)}</select>
                    <select className="input w-36" value={filters.session_id || ''} onChange={(e) => reload({ session_id: e.target.value || undefined })}><option value="">Entry session</option>{sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
                    <select className="input w-40" value={filters.status || ''} onChange={(e) => reload({ status: e.target.value || undefined })}><option value="">All students</option><option value="active">Still studying</option><option value="graduated">Graduated</option><option value="certificate">Certificate issued</option></select>
                    <form onSubmit={(ev) => { ev.preventDefault(); reload({ search: ev.target.search.value || undefined }); }} className="relative">
                        <MagnifyingGlassIcon className="absolute left-2.5 top-2.5 h-4 w-4 text-gray-400" />
                        <input name="search" defaultValue={filters.search} placeholder="Name or matric no" className="input w-52 pl-8" />
                    </form>
                </div>}>
                {!rows.length ? <Empty title="No students">Change the filters to see students.</Empty> : (
                    <div className="overflow-x-auto">
                        <table className="table-std">
                            <thead><tr><th>Matric no</th><th>Name</th>{isKasu && <th>College</th>}<th>Programme</th><th>Entry</th><th>Status</th><th>Letters</th><th>Issued</th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {rows.map((s) => (
                                    <tr key={s.id} className="align-top">
                                        <td className="whitespace-nowrap font-mono text-xs"><Link href={route('students.show', s.id)} className="text-brand-700 hover:underline">{s.number}</Link></td>
                                        <td className="font-medium text-gray-900">{s.name}</td>
                                        {isKasu && <td className="font-mono text-xs">{s.school}</td>}
                                        <td>{s.programme}</td>
                                        <td className="whitespace-nowrap">{s.entry_session}</td>
                                        <td><StatusBadge status={s.status} />{s.certificate_issued_at && <div className="mt-1 text-[11px] text-gray-500">Certificate {s.certificate_issued_at}</div>}</td>
                                        <td className="whitespace-nowrap">
                                            <div className="flex flex-wrap gap-1.5">
                                                <LetterButton studentId={s.id} type="admission" refusal={s.admission_refusal} label="Admission" />
                                                <LetterButton studentId={s.id} type="twc" refusal={s.twc_refusal} label="To Whom It May Concern" />
                                            </div>
                                            {s.twc_refusal && <div className="mt-1 max-w-[18rem] text-[11px] text-gray-500">{s.twc_refusal}</div>}
                                            {isKasu && <button className="mt-1 inline-flex items-center gap-1 text-[11px] font-semibold text-brand-700 hover:underline" onClick={() => setCert(s)}><CheckBadgeIcon className="h-3.5 w-3.5" /> {s.certificate_issued_at ? 'Clear certificate issued' : 'Mark certificate issued'}</button>}
                                        </td>
                                        <td className="text-xs">
                                            {s.letters.length === 0 ? <span className="text-gray-400">None yet</span> : s.letters.map((l) => (
                                                <div key={l.id} className="mb-1 whitespace-nowrap">
                                                    <span className={l.revoked ? 'text-gray-400 line-through' : 'font-mono'}>{l.reference}</span>
                                                    {l.reissued && <span className="ml-1 rounded bg-amber-100 px-1 text-[10px] font-semibold text-amber-800">re-issued</span>}
                                                    {l.revoked ? <span className="ml-1 rounded bg-red-100 px-1 text-[10px] font-semibold text-red-700" title={l.revoke_reason}>revoked</span>
                                                        : isKasu && <button className="ml-1 inline-flex items-center gap-0.5 text-[11px] font-semibold text-red-700 hover:underline" onClick={() => { revokeForm.reset(); setRevoking(l); }}><NoSymbolIcon className="h-3 w-3" /> Revoke</button>}
                                                </div>
                                            ))}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <div className="p-4"><Pagination links={students.links} /></div>
            </Card>

            <FormModal show={!!revoking} onClose={() => setRevoking(null)} title={`Revoke ${revoking?.reference || ''}`}
                footer={<><button className="btn-secondary" onClick={() => setRevoking(null)}>Cancel</button><button className="btn-danger" disabled={revokeForm.processing} onClick={() => revokeForm.post(route('admin.letters.revoke', revoking.id), { preserveScroll: true, onSuccess: () => setRevoking(null) })}>Revoke letter</button></>}>
                <p className="mb-3 text-sm text-gray-600">The QR verification page will show this letter as revoked. The next download of this letter type gets a new reference number.</p>
                <Field label="Reason" error={revokeForm.errors.reason}><Input value={revokeForm.data.reason} onChange={(e) => revokeForm.setData('reason', e.target.value)} placeholder="e.g. Issued with a wrong name" /></Field>
            </FormModal>
            <ConfirmModal show={!!cert} onClose={() => setCert(null)} title={cert?.certificate_issued_at ? 'Clear "certificate issued"?' : 'Mark the certificate as issued?'} confirmLabel={cert?.certificate_issued_at ? 'Clear' : 'Mark issued'}
                onConfirm={() => router.post(route('admin.students.certificate', cert.id), { issued: !cert.certificate_issued_at }, { preserveScroll: true, onFinish: () => setCert(null) })}>
                {cert?.certificate_issued_at
                    ? <>The college will be able to generate the To Whom It May Concern letter for {cert?.name} again.</>
                    : <>Once the certificate of {cert?.name} is issued, the college can no longer generate the To Whom It May Concern letter. KASU admins still can; it is marked "Re-issued".</>}
            </ConfirmModal>
        </AppLayout>
    );
}
