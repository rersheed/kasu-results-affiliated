import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import { ArrowDownTrayIcon, ArrowUpTrayIcon, DocumentArrowUpIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import FilterBar from '@/Components/FilterBar';
import ScoreTabs from '@/Components/ScoreTabs';
import BatchBanner from '@/Components/BatchBanner';
import { Card, Empty, Notice, PageHeader, ProgressBar, toast } from '@/Components/UI';
import { fmt } from '@/lib/grading';

const show = (v, mode) => !v ? '—' : v.special_code || (mode === 'split' ? `${fmt(v.ca)} + ${fmt(v.exam)} = ${fmt(v.total)}` : fmt(v.total));

export default function Upload(props) {
    const { scope, filterOptions, courses = [], type, course_id, mode, batch, blockReason, stageLabel } = props;
    const [file, setFile] = useState(null);
    const [progress, setProgress] = useState(0);
    const [busy, setBusy] = useState(false);
    const [preview, setPreview] = useState(null);
    const setType = (t) => router.get(route('scores.upload'), { ...scope, type: t, course_id }, { preserveScroll: true });
    const templateHref = scope && (type === 'semester' ? route('scores.template', { type: 'semester', ...scope }) : course_id ? route('scores.template', { type: 'course', ...scope, course_id }) : null);

    async function upload() {
        const fd = new FormData();
        Object.entries(scope).forEach(([k, v]) => fd.append(k, v));
        if (type === 'course') fd.append('course_id', course_id);
        fd.append('file', file);
        setBusy(true); setProgress(0);
        try {
            const { data } = await axios.post(route('scores.upload.preview', { type }), fd, { onUploadProgress: (e) => setProgress(Math.round((e.loaded * 100) / (e.total || 1))) });
            setPreview(data);
        } catch (e) { toast(e.response?.data?.message || 'Upload failed.', 'error'); }
        setBusy(false);
    }
    async function commit() {
        setBusy(true);
        try {
            const { data } = await axios.post(route('scores.upload.commit', preview.batch_id));
            toast(data.message);
            if (data.errors.length) toast(data.errors.slice(0, 3).join(' · '), 'error');
            setPreview(null); setFile(null);
        } catch (e) { toast(e.response?.data?.message || 'Could not save.', 'error'); }
        setBusy(false);
    }
    async function discard() {
        await axios.post(route('scores.upload.discard', preview.batch_id));
        setPreview(null); setFile(null);
    }

    return (
        <AppLayout title="Score entry · Excel upload">
            <Head title="Excel upload" />
            <PageHeader title="Excel upload" subtitle="Download a template filled with the registered students, enter the scores in Excel, and upload it back. You see a preview before anything is saved." />
            <ScoreTabs scope={scope} />
            <FilterBar options={filterOptions} value={scope} routeName="scores.upload" extra={{ type }} />
            {scope && <BatchBanner batch={batch} blockReason={blockReason} stageLabel={stageLabel} />}
            {!scope ? <Card><Empty title="Choose what to upload">Pick the college, programme, session, level and semester above.</Empty></Card> : (
                <div className="grid gap-4 lg:grid-cols-3">
                    <Card title="1. Choose a template" className="lg:col-span-1">
                        <div className="space-y-3">
                            {[['course', 'One course', 'For a lecturer who sends one sheet per course.'], ['semester', 'Whole semester', 'One sheet with every course as a column, like the broadsheet.']].map(([t, label, hint]) => (
                                <label key={t} className={`flex cursor-pointer gap-3 rounded-lg border p-3 ${type === t ? 'border-brand-500 bg-brand-50' : 'border-gray-200'}`}>
                                    <input type="radio" className="mt-1 text-brand-600" checked={type === t} onChange={() => setType(t)} />
                                    <span><span className="block text-sm font-semibold">{label}</span><span className="text-xs text-gray-500">{hint}</span></span>
                                </label>
                            ))}
                            {type === 'course' && (
                                <select className="input" value={course_id || ''} onChange={(e) => router.get(route('scores.upload'), { ...scope, type, course_id: e.target.value }, { preserveScroll: true })}>
                                    <option value="">Choose course…</option>
                                    {courses.filter((c) => c.editable !== false || !props.officer).map((c) => <option key={c.id} value={c.id}>{c.code} — {c.title}</option>)}
                                </select>
                            )}
                            {templateHref ? <a href={templateHref} className="btn-secondary w-full"><ArrowDownTrayIcon className="h-4 w-4" /> Download template</a> : <button className="btn-secondary w-full" disabled>Download template</button>}
                        </div>
                    </Card>
                    <Card title="2. Upload the filled sheet" className="lg:col-span-2">
                        {blockReason ? <Notice tone="info">{blockReason}</Notice> : (
                            <div className="space-y-4">
                                <label className="flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-gray-300 px-6 py-8 text-center hover:border-brand-400 hover:bg-brand-50/40">
                                    <DocumentArrowUpIcon className="h-10 w-10 text-brand-500" />
                                    <span className="mt-2 text-sm font-semibold text-gray-700">{file ? file.name : 'Click to choose an Excel file (.xlsx)'}</span>
                                    <span className="text-xs text-gray-500">Use the template from step 1. Up to 10 MB.</span>
                                    <input type="file" accept=".xlsx,.xls,.csv" className="hidden" onChange={(e) => { setFile(e.target.files[0]); setPreview(null); }} />
                                </label>
                                {busy && progress > 0 && progress < 100 && <ProgressBar value={progress} />}
                                <button className="btn-primary" disabled={!file || busy || (type === 'course' && !course_id)} onClick={upload}><ArrowUpTrayIcon className="h-4 w-4" /> Upload and check</button>
                            </div>
                        )}
                    </Card>
                    {preview && (
                        <Card title="3. Check and save" className="lg:col-span-3" actions={<><button className="btn-secondary btn-sm" onClick={discard}>Discard</button><button className="btn-primary btn-sm" disabled={busy || !preview.rows.length} onClick={commit}>Save {preview.rows.length} scores</button></>}>
                            <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                                {[['New', preview.counts.new, 'text-green-700'], ['Changed', preview.counts.changed, 'text-amber-700'], ['Unchanged', preview.counts.same, 'text-gray-600'], ['Errors', preview.errors.length, 'text-red-600']].map(([l, n, c]) => (
                                    <div key={l} className="rounded-lg border p-3 text-center"><div className={`text-2xl font-bold ${c}`}>{n}</div><div className="text-xs uppercase text-gray-500">{l}</div></div>
                                ))}
                            </div>
                            {preview.errors.length > 0 && (
                                <div className="mb-4 rounded-lg border border-red-200 bg-red-50 p-3">
                                    <div className="mb-1 text-sm font-semibold text-red-800">These rows will be skipped:</div>
                                    <ul className="max-h-40 space-y-0.5 overflow-y-auto text-xs text-red-800">{preview.errors.map((e, i) => <li key={i}>Row {e.line}{e.name ? ` (${e.name})` : ''}: {e.message}</li>)}</ul>
                                </div>
                            )}
                            {preview.rows.length ? (
                                <div className="max-h-96 overflow-y-auto rounded border">
                                    <table className="table-std"><thead><tr><th>Matric no</th><th>Name</th><th>Course</th><th className="text-center">Old</th><th className="text-center">New</th><th>Status</th></tr></thead>
                                        <tbody>{preview.rows.map((r, i) => (
                                            <tr key={i}><td className="font-mono text-xs">{r.reg_no}</td><td>{r.name}</td><td>{r.course}</td><td className="text-center text-gray-500">{show(r.old, mode)}</td><td className="text-center font-semibold">{show(r.new, mode)}</td>
                                                <td><span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${r.status === 'new' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-800'}`}>{r.status}</span></td></tr>
                                        ))}</tbody></table>
                                </div>
                            ) : <Empty title="Nothing new to save">Every score in the file matches what is already saved.</Empty>}
                        </Card>
                    )}
                </div>
            )}
        </AppLayout>
    );
}
