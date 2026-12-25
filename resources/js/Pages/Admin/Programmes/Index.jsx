import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PlusIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import { Card, ConfirmModal, Empty, Field, FormModal, Input, PageHeader } from '@/Components/UI';

export default function Programmes({ programmes }) {
    const [importing, setImporting] = useState(false);
    const [editing, setEditing] = useState(null);
    const [del, setDel] = useState(null);
    const form = useForm({ name: '', code: '' });
    const open = (p) => { form.clearErrors(); form.setData(p ? { name: p.name, code: p.code } : { name: '', code: '' }); setEditing(p || 'new'); };
    const submit = (e) => { e?.preventDefault(); const o = { onSuccess: () => setEditing(null) }; editing === 'new' ? form.post(route('admin.programmes.store'), o) : form.put(route('admin.programmes.update', editing.id), o); };
    return (
        <AppLayout title="Programmes">
            <Head title="Programmes" />
            <PageHeader title="Programmes" subtitle="Each diploma programme runs over four semesters. Its courses are set in curricula; each intake follows one curriculum." actions={<><ImportButtons type="programmes" title="programmes" onUpload={() => setImporting(true)} /><button className="btn-primary" onClick={() => open(null)}><PlusIcon className="h-4 w-4" /> Add programme</button></>} />
            <Card bodyClass="p-0">
                {!programmes.length ? <Empty title="No programmes yet" /> : (
                    <table className="table-std">
                        <thead><tr><th>Programme</th><th>Code</th><th className="text-center">Curricula</th><th className="text-center">Colleges</th><th></th></tr></thead>
                        <tbody className="divide-y divide-gray-100">
                            {programmes.map((p) => (
                                <tr key={p.id}>
                                    <td className="font-semibold">{p.name}</td><td className="font-mono text-xs">{p.code}</td>
                                    <td className="text-center">{p.curricula_count}{p.curricula_count > 0 && <span className="text-xs text-gray-500"> ({p.active_curricula_count} active)</span>}</td><td className="text-center">{p.schools_count}</td>
                                    <td className="whitespace-nowrap text-right">
                                        <Link className="btn-primary btn-sm" href={route('admin.curricula.index', { programme_id: p.id })}>Curricula</Link>{' '}
                                        <button className="btn-secondary btn-sm" onClick={() => open(p)}>Edit</button>{' '}
                                        <button className="btn-secondary btn-sm text-red-600" onClick={() => setDel(p)}>Delete</button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </Card>
            <FormModal show={!!editing} onClose={() => setEditing(null)} title={editing === 'new' ? 'Add programme' : 'Edit programme'} maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setEditing(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={submit}>Save</button></>}>
                <form onSubmit={submit} className="space-y-4">
                    <Field label="Name" error={form.errors.name}><Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="Diploma in Education (Primary Education Studies)" /></Field>
                    <Field label="Code" error={form.errors.code}><Input value={form.data.code} onChange={(e) => form.setData('code', e.target.value.toUpperCase())} placeholder="DPE" /></Field>
                </form>
            </FormModal>
            <ConfirmModal show={!!del} tone="danger" onClose={() => setDel(null)} title="Delete programme?" confirmLabel="Delete" onConfirm={() => router.delete(route('admin.programmes.destroy', del.id), { onFinish: () => setDel(null) })}>
                {del?.name} will be deleted. Programmes with students cannot be deleted.
            </ConfirmModal>
            <ImportModal show={importing} onClose={() => setImporting(false)} type="programmes" title="Programmes" filled reload={['programmes']} />
        </AppLayout>
    );
}
