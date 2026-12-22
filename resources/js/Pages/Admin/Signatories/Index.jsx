import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { PlusIcon, DocumentDuplicateIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ConfirmModal, Empty, Field, FormModal, Input, PageHeader } from '@/Components/UI';

export default function Signatories({ sessions, session, signatories }) {
    const [editing, setEditing] = useState(null);
    const [del, setDel] = useState(null);
    const form = useForm({ name: '', title: '', position: 'left', sort: 1, signature: null });
    const [preview, setPreview] = useState(null);
    // Show the chosen file before saving; free the object URL when it changes.
    useEffect(() => {
        if (!form.data.signature) { setPreview(null); return undefined; }
        const url = URL.createObjectURL(form.data.signature);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [form.data.signature]);
    const open = (s) => { form.clearErrors(); form.setData(s ? { name: s.name, title: s.title, position: s.position, sort: s.sort, signature: null } : { name: '', title: '', position: 'left', sort: signatories.length + 1, signature: null }); setEditing(s || 'new'); };
    const submit = () => { const o = { forceFormData: true, preserveScroll: true, onSuccess: () => setEditing(null) }; editing === 'new' ? form.post(route('admin.signatories.store', session.id), o) : form.post(route('admin.signatories.update', editing.id), o); };
    return (
        <AppLayout title="Signatories">
            <Head title="Signatories" />
            <PageHeader title="Signatories" subtitle="The names, titles and signatures printed at the foot of every result sheet. Saved per session, so old results keep their signatories."
                actions={<>
                    <select className="input w-40" value={session?.id || ''} onChange={(e) => router.get(route('admin.signatories.index'), { session_id: e.target.value })}>{sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
                    <button className="btn-secondary" onClick={() => router.post(route('admin.signatories.copy', session.id))}><DocumentDuplicateIcon className="h-4 w-4" /> Copy from previous</button>
                    <button className="btn-primary" onClick={() => open(null)}><PlusIcon className="h-4 w-4" /> Add signatory</button>
                </>} />
            {!signatories.length ? <Card><Empty title={`No signatories for ${session?.name}`}>Add one, or copy them from the previous session.</Empty></Card> : (
                <div className="grid gap-4 md:grid-cols-3">
                    {['left', 'center', 'right'].map((pos) => (
                        <Card key={pos} title={`${pos[0].toUpperCase() + pos.slice(1)} of the sheet`}>
                            {signatories.filter((s) => s.position === pos).map((s) => (
                                <div key={s.id} className="mb-3 rounded-lg border p-4 text-center">
                                    <div className="flex h-14 items-center justify-center">{s.signature_url ? <img src={s.signature_url} className="max-h-14" alt={`Signature of ${s.name}`} /> : s.signature_missing ? <span className="rounded bg-red-50 px-2 py-1 text-xs font-semibold text-red-700">Signature image not found, upload it again</span> : <span className="text-xs text-gray-400">No signature image</span>}</div>
                                    <div className="mt-1 border-t pt-1 font-semibold">{s.name}</div>
                                    <div className="text-xs text-gray-600">{s.title}</div>
                                    <div className="mt-3 flex justify-center gap-2"><button className="btn-secondary btn-sm" onClick={() => open(s)}>Edit</button><button className="btn-secondary btn-sm text-red-600" onClick={() => setDel(s)}>Remove</button></div>
                                </div>
                            ))}
                        </Card>
                    ))}
                </div>
            )}
            <FormModal show={!!editing} onClose={() => setEditing(null)} title={editing === 'new' ? `Add signatory · ${session?.name}` : 'Edit signatory'} maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setEditing(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={submit}>Save</button></>}>
                <div className="space-y-4">
                    <Field label="Name" error={form.errors.name}><Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} /></Field>
                    <Field label="Title" error={form.errors.title}><Input value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} placeholder="Director, Institute of Education" /></Field>
                    <div className="grid grid-cols-2 gap-4">
                        <Field label="Position"><select className="input" value={form.data.position} onChange={(e) => form.setData('position', e.target.value)}><option value="left">Left</option><option value="center">Centre</option><option value="right">Right</option></select></Field>
                        <Field label="Order"><Input type="number" value={form.data.sort} onChange={(e) => form.setData('sort', e.target.value)} /></Field>
                    </div>
                    <Field label="Signature image (PNG or JPG, up to 1 MB; transparent background works best)" error={form.errors.signature}><input type="file" accept="image/png,image/jpeg" className="text-sm" onChange={(e) => form.setData('signature', e.target.files[0] || null)} /></Field>
                    <div className="flex h-20 items-center justify-center rounded-lg border border-dashed bg-gray-50">
                        {preview ? <img src={preview} className="max-h-16" alt="Chosen signature" />
                            : editing && editing !== 'new' && editing.signature_url ? <img src={editing.signature_url} className="max-h-16" alt="Current signature" />
                            : editing && editing !== 'new' && editing.signature_missing ? <span className="text-xs font-semibold text-red-700">Signature image not found, upload it again</span>
                            : <span className="text-xs text-gray-400">No image chosen</span>}
                    </div>
                    {form.progress && <div className="text-xs text-gray-500">Uploading… {form.progress.percentage}%</div>}
                </div>
            </FormModal>
            <ConfirmModal show={!!del} tone="danger" onClose={() => setDel(null)} title="Remove signatory?" confirmLabel="Remove" onConfirm={() => router.delete(route('admin.signatories.destroy', del.id), { onFinish: () => setDel(null) })}>{del?.name} will no longer print on {session?.name} results.</ConfirmModal>
        </AppLayout>
    );
}
