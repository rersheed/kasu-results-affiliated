import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { DocumentDuplicateIcon, PlusIcon, ArrowsRightLeftIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ConfirmModal, Empty, Field, FormModal, Input, PageHeader, StatusBadge } from '@/Components/UI';

export default function Curricula({ programmes, filters, allProgrammes, canManage }) {
    const [creating, setCreating] = useState(null);
    const [copying, setCopying] = useState(null);
    const [status, setStatus] = useState(null);
    const form = useForm({ programme_id: '', name: '', notes: '' });
    const copyForm = useForm({ name: '' });
    const openNew = (p) => { form.clearErrors(); form.setData({ programme_id: p?.id || filters.programme_id || allProgrammes[0]?.id || '', name: '', notes: '' }); setCreating(true); };
    const openCopy = (c, p) => { copyForm.clearErrors(); copyForm.setData('name', `${p.code} ${new Date().getFullYear()} Curriculum`); setCopying(c); };
    return (
        <AppLayout title="Curricula">
            <Head title="Curricula" />
            <PageHeader title="Curricula"
                subtitle="A curriculum holds a programme's courses for all four semesters. Each intake (the class that entered in a session) follows one curriculum from Diploma 1 to the end, so classes on older and newer curricula can run side by side."
                actions={<>
                    <select className="input w-56" value={filters.programme_id || ''} onChange={(e) => router.get(route('admin.curricula.index'), e.target.value ? { programme_id: e.target.value } : {})}>
                        <option value="">All programmes</option>{allProgrammes.map((p) => <option key={p.id} value={p.id}>{p.code} · {p.name}</option>)}
                    </select>
                    <Link href={route('admin.intakes.index')} className="btn-secondary"><ArrowsRightLeftIcon className="h-4 w-4" /> Intake mapping</Link>
                    {canManage && <button className="btn-primary" onClick={() => openNew(null)}><PlusIcon className="h-4 w-4" /> New curriculum</button>}
                </>} />
            {!programmes.length && <Card><Empty title="No programmes yet">Add a programme under Programmes first.</Empty></Card>}
            <div className="space-y-4">
                {programmes.map((p) => (
                    <Card key={p.id} title={`${p.code} · ${p.name}`} bodyClass="p-0"
                        actions={canManage && <button className="btn-secondary btn-sm" onClick={() => openNew(p)}><PlusIcon className="h-4 w-4" /> New</button>}>
                        {!p.curricula.length ? <Empty title="No curriculum yet">Create one and add its courses, or copy another curriculum.</Empty> : (
                            <table className="table-std">
                                <thead><tr><th>Curriculum</th><th>Status</th><th>Intakes using it</th><th className="text-center">Courses</th><th className="text-center">Students</th><th></th></tr></thead>
                                <tbody className="divide-y divide-gray-100">
                                    {p.curricula.map((c) => (
                                        <tr key={c.id}>
                                            <td><Link href={route('curricula.show', c.id)} className="font-semibold text-brand-700 hover:underline">{c.name}</Link>{c.notes && <div className="max-w-md truncate text-xs text-gray-500" title={c.notes}>{c.notes}</div>}</td>
                                            <td><StatusBadge status={c.status} /></td>
                                            <td className="text-xs">{c.intakes.length ? c.intakes.join(', ') : <span className="text-gray-400">none</span>}</td>
                                            <td className="text-center">{c.courses_count}</td>
                                            <td className="text-center">{c.students_count}</td>
                                            <td className="whitespace-nowrap text-right">
                                                <Link className="btn-secondary btn-sm" href={route('curricula.show', c.id)}>{canManage && c.status !== 'retired' ? 'Edit' : 'View'}</Link>{' '}
                                                {canManage && <>
                                                    <button className="btn-secondary btn-sm" onClick={() => openCopy(c, p)}><DocumentDuplicateIcon className="h-4 w-4" /> Copy</button>{' '}
                                                    {c.status !== 'active' && <button className="btn-secondary btn-sm text-green-700" onClick={() => setStatus({ c, to: 'active' })}>Activate</button>}
                                                    {c.status === 'active' && <button className="btn-secondary btn-sm text-gray-600" onClick={() => setStatus({ c, to: 'retired' })}>Retire</button>}
                                                </>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </Card>
                ))}
            </div>
            <FormModal show={!!creating} onClose={() => setCreating(null)} title="New curriculum" maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setCreating(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={() => form.post(route('admin.curricula.store'))}>Create draft</button></>}>
                <div className="space-y-4">
                    <Field label="Programme" error={form.errors.programme_id}><select className="input" value={form.data.programme_id} onChange={(e) => form.setData('programme_id', e.target.value)}>{allProgrammes.map((p) => <option key={p.id} value={p.id}>{p.code} · {p.name}</option>)}</select></Field>
                    <Field label="Name" error={form.errors.name} hint="For example: DPE 2026 Curriculum"><Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} /></Field>
                    <Field label="Notes" error={form.errors.notes}><textarea className="input" rows={3} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} placeholder="What changed and why (optional)" /></Field>
                    <p className="text-xs text-gray-500">Tip: to change an existing curriculum for a new intake, use <b>Copy</b> on it instead; all four semesters and the elective rules are copied into a draft you can edit.</p>
                </div>
            </FormModal>
            <FormModal show={!!copying} onClose={() => setCopying(null)} title={`Copy ${copying?.name || ''}`} maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setCopying(null)}>Cancel</button><button className="btn-primary" disabled={copyForm.processing} onClick={() => copyForm.post(route('admin.curricula.copy', copying.id))}>Copy into a draft</button></>}>
                <div className="space-y-3">
                    <p className="text-sm text-gray-600">All four semesters and the elective rules are copied into a new draft. Edit the draft, activate it, then map the intake that should follow it.</p>
                    <Field label="Name of the new curriculum" error={copyForm.errors.name}><Input value={copyForm.data.name} onChange={(e) => copyForm.setData('name', e.target.value)} /></Field>
                </div>
            </FormModal>
            <ConfirmModal show={!!status} onClose={() => setStatus(null)} tone={status?.to === 'retired' ? 'danger' : 'primary'}
                title={status?.to === 'active' ? `Activate ${status?.c.name}?` : `Retire ${status?.c.name}?`} confirmLabel={status?.to === 'active' ? 'Activate' : 'Retire'}
                onConfirm={() => router.post(route('admin.curricula.status', status.c.id), { status: status.to }, { preserveScroll: true, onFinish: () => setStatus(null) })}>
                {status?.to === 'active'
                    ? 'Once active, it can be mapped to intakes. When students have registrations, used courses can only have their title and credit units changed.'
                    : 'Students already on it keep it until they finish. No new intake can be mapped to it.'}
            </ConfirmModal>
        </AppLayout>
    );
}
