import { Head, router, useForm } from '@inertiajs/react';
import { PlusIcon, TrashIcon } from '@heroicons/react/24/outline';
import { useEffect, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import { Card, Notice, PageHeader } from '@/Components/UI';

function Rows({ rows, setRows, cols }) {
    return (
        <table className="table-std">
            <thead><tr>{cols.map((c) => <th key={c.key}>{c.label}</th>)}<th></th></tr></thead>
            <tbody className="divide-y divide-gray-100">
                {rows.map((r, i) => (
                    <tr key={i}>
                        {cols.map((c) => (
                            <td key={c.key}>
                                {c.options ? <select className="input" value={r[c.key]} onChange={(e) => { const x = [...rows]; x[i] = { ...r, [c.key]: e.target.value }; setRows(x); }}>{c.options.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
                                    : <input className="input" type={c.type || 'text'} step="0.01" value={r[c.key] ?? ''} onChange={(e) => { const x = [...rows]; x[i] = { ...r, [c.key]: e.target.value }; setRows(x); }} />}
                            </td>
                        ))}
                        <td><button className="rounded p-1.5 text-gray-400 hover:bg-red-50 hover:text-red-600" onClick={() => setRows(rows.filter((_, j) => j !== i))}><TrashIcon className="h-4 w-4" /></button></td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

export default function Grading({ sessions, session, bands, classBands, codes }) {
    const [importing, setImporting] = useState(false);
    const scale = useForm({ bands: bands.map((b) => ({ ...b })) });
    // After an Excel import the saved scale comes back from the server: show it.
    useEffect(() => { scale.setData('bands', bands.map((b) => ({ ...b }))); }, [JSON.stringify(bands)]);
    const classes = useForm({ bands: classBands.map((b) => ({ label: b.label, min_cgpa: b.min_cgpa, max_cgpa: b.max_cgpa })) });
    const codeForm = useForm({ codes: codes.map((c) => ({ code: c.code, label: c.label, counts_as: c.counts_as })) });
    return (
        <AppLayout title="Grading">
            <Head title="Grading" />
            <PageHeader title="Grading" subtitle="The grading scale is saved per session, so old results keep the scale they were calculated with." actions={
                <select className="input w-40" value={session?.id || ''} onChange={(e) => router.get(route('admin.grading.index'), { session_id: e.target.value })}>{sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>} />
            <div className="grid gap-4 xl:grid-cols-2">
                <Card title={`Grading scale · ${session?.name}`} bodyClass="p-0" actions={<>
                    <button className="btn-secondary btn-sm" onClick={() => scale.setData('bands', [...scale.data.bands, { min: '', max: '', grade: '', point: '' }])}><PlusIcon className="h-4 w-4" /> Band</button>
                    {session && <ImportButtons type="grading" params={{ session_id: session.id }} title="grading bands" templateLabel="Template" currentLabel="Current scale" filled onUpload={() => setImporting(true)} />}
                    <button className="btn-primary btn-sm" disabled={scale.processing} onClick={() => scale.put(route('admin.grading.scale', session.id), { preserveScroll: true })}>Save and recalculate</button></>}>
                    {scale.errors.bands && <div className="p-3"><Notice tone="danger">{scale.errors.bands}</Notice></div>}
                    <Rows rows={scale.data.bands} setRows={(x) => scale.setData('bands', x)} cols={[{ key: 'min', label: 'From score', type: 'number' }, { key: 'max', label: 'To score', type: 'number' }, { key: 'grade', label: 'Grade' }, { key: 'point', label: 'Grade point', type: 'number' }]} />
                    <p className="px-4 py-3 text-xs text-gray-500">Saving re-grades every score of {session?.name} and recalculates GPA and CGPA.</p>
                </Card>
                <div className="space-y-4">
                    <Card title="Classes of diploma (by final CGPA)" bodyClass="p-0" actions={<>
                        <button className="btn-secondary btn-sm" onClick={() => classes.setData('bands', [...classes.data.bands, { label: '', min_cgpa: '', max_cgpa: '' }])}><PlusIcon className="h-4 w-4" /> Class</button>
                        <button className="btn-primary btn-sm" disabled={classes.processing} onClick={() => classes.put(route('admin.grading.classes'), { preserveScroll: true })}>Save</button></>}>
                        <Rows rows={classes.data.bands} setRows={(x) => classes.setData('bands', x)} cols={[{ key: 'label', label: 'Class' }, { key: 'min_cgpa', label: 'From CGPA', type: 'number' }, { key: 'max_cgpa', label: 'To CGPA', type: 'number' }]} />
                    </Card>
                    <Card title="Special codes" bodyClass="p-0" actions={<>
                        <button className="btn-secondary btn-sm" onClick={() => codeForm.setData('codes', [...codeForm.data.codes, { code: '', label: '', counts_as: 'zero' }])}><PlusIcon className="h-4 w-4" /> Code</button>
                        <button className="btn-primary btn-sm" disabled={codeForm.processing} onClick={() => codeForm.put(route('admin.grading.codes'), { preserveScroll: true })}>Save</button></>}>
                        {codeForm.errors.codes && <div className="p-3"><Notice tone="danger">{codeForm.errors.codes}</Notice></div>}
                        <Rows rows={codeForm.data.codes} setRows={(x) => codeForm.setData('codes', x)} cols={[{ key: 'code', label: 'Code' }, { key: 'label', label: 'Meaning' }, { key: 'counts_as', label: 'How it counts', options: [['zero', 'As a fail (0 points)'], ['exclude', 'Left out until resolved']] }]} />
                    </Card>
                </div>
            </div>
            {session && <ImportModal show={importing} onClose={() => setImporting(false)} type="grading" title={`Grading bands · ${session.name}`} params={{ session_id: session.id }} filled reload={['bands']} />}
        </AppLayout>
    );
}
